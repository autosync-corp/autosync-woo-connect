<?php
/**
 * Plugin Name: AutoSync Woo Connect
 * Description: Bridges AutoSync's real tire/wheel catalog into WooCommerce's
 *              headless Store API cart/checkout. The AutoSync catalog is never
 *              synced into WooCommerce - two generic hidden products (Wheel,
 *              Tire) carry the real SKU/brand as cart-item metadata, and the
 *              real price is verified server-side against the live AutoSync
 *              API on every total calculation, never trusted from the browser.
 * Version: 0.10.19
 *
 * Install: upload the zip via Plugins -> Add New Plugin -> Upload Plugin,
 * then Activate. After the first install, updates are automatic (see below) -
 * WordPress will show a normal "Update available" notice on the Plugins page,
 * no manual re-download/re-upload needed. Check the Version number above/in
 * the Plugins list to confirm an update actually took - bump it on every edit.
 */

if (!defined('ABSPATH')) exit; // no direct access

// ── Self-update via the plugin's own GitHub repo ────────────────────────────
// This plugin is developed inside the autosynccore monorepo, but distributed
// from its own dedicated public repo (autosync-corp/autosync-woo-connect) -
// autosynccore is private, and a client-managed WordPress site can't check a
// private repo for updates without an embedded access token, which isn't
// worth the risk for a plugin that has no secrets in it to begin with (API
// keys/fee config live in fee-config.php/client.js, never here).
//
// Tracks the 'main' branch's Version header directly (not GitHub Releases/
// tags) - bump the version above, publish to that branch, done. Using any
// branch name other than 'master' skips PUC's tag/release-first fallback
// logic entirely, so this is intentionally never named 'master'.
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$aswbUpdateChecker = PucFactory::buildUpdateChecker(
    'https://github.com/autosync-corp/autosync-woo-connect/',
    __FILE__,
    'autosync-woo-connect'
);
$aswbUpdateChecker->setBranch('main');

// ── Auto-provision a placeholder shipping method, on every zone missing one ─
// Checkout requires a real shipping rate whenever an order needs shipping -
// with zero methods configured anywhere, checkout fails outright ("this order
// requires a shipping option"). The real shipping CHARGE from autosyncadmin is
// priced onto whichever rate this provides (see aswb_price_shipping_rates
// below), so this is both the rate checkout selects and the line it is paid on,
// customer-facing title just "Standard Shipping" (clean - the client manages
// real orders/shipping through this same wp-admin, so nothing engineering-
// internal should leak into what they or their customers see). Idempotent:
// skips any zone that already has a method (including a developer's own
// manually-configured zone), and only runs once per site via the option flag.
register_activation_hook(__FILE__, 'aswb_provision_shipping_methods');
add_action('admin_init', function () {
    // register_activation_hook only fires on a fresh install, not a re-upload
    // over an existing one - this catches that case on the next admin visit.
    if (get_option('aswb_shipping_provisioned_v3')) return;
    aswb_provision_shipping_methods();
    update_option('aswb_shipping_provisioned_v3', 1);
});

// Handle the manual "Run shipping provisioning now" button on the settings page -
// added because the automatic run (above) produced no visible effect on the real
// site and there's no server-log access to see why silently. This makes the
// attempt observable: every zone checked, and exactly what happened to it, is
// stored in aswb_shipping_provision_log and displayed on the settings page.
add_action('admin_post_aswb_run_shipping_provisioning', function () {
    if (!current_user_can('manage_options')) wp_die('Unauthorized');
    check_admin_referer('aswb_run_shipping_provisioning');
    aswb_provision_shipping_methods();
    wp_redirect(add_query_arg('aswb_ran', '1', admin_url('options-general.php?page=aswb-settings')));
    exit;
});

function aswb_provision_shipping_methods() {
    $log = [];
    if (!class_exists('WC_Shipping_Zones') || !class_exists('WC_Shipping_Zone')) {
        $log[] = 'WooCommerce shipping-zone classes not found - is WooCommerce active?';
        update_option('aswb_shipping_provision_log', $log);
        return;
    }
    try {
        $zoneIds = [0]; // zone 0 = the always-existing "Locations not covered by your other zones"
        foreach (WC_Shipping_Zones::get_zones() as $zone) {
            $zoneIds[] = $zone['id'];
        }
        foreach (array_unique($zoneIds) as $zoneId) {
            $zone = new WC_Shipping_Zone($zoneId);
            $existing = $zone->get_shipping_methods();
            $enabledCount = 0;
            foreach ($existing as $m) {
                $isEnabled = method_exists($m, 'is_enabled') ? $m->is_enabled() : ($m->enabled === 'yes');
                if ($isEnabled) $enabledCount++;
            }
            if ($enabledCount > 0) {
                $log[] = "Zone $zoneId (\"{$zone->get_zone_name()}\"): already has $enabledCount enabled method(s) - skipped.";
                continue;
            }
            if (!empty($existing)) {
                // A method exists (probably our own earlier attempt) but none are
                // enabled - WooCommerce doesn't default a newly-added instance to
                // enabled, and the earlier version of this function never set it
                // explicitly. Enable the first one instead of adding a duplicate.
                $m = reset($existing);
                update_option('woocommerce_' . $m->id . '_' . $m->instance_id . '_settings',
                    array_merge($m->instance_settings, ['enabled' => 'yes', 'title' => 'Standard Shipping']));
                $log[] = "Zone $zoneId (\"{$zone->get_zone_name()}\"): found a disabled method (instance {$m->instance_id}) - enabled it.";
                continue;
            }
            // Free Shipping rather than a Flat Rate: it has no cost field in
            // wp-admin to edit, and aswb_price_shipping_rates overrides the cost
            // anyway. A Flat Rate would put an editable $0 box in front of the
            // client that looks like it sets the shipping price and does not -
            // autosyncadmin is the only place that number comes from.
            $instanceId = $zone->add_shipping_method('free_shipping');
            if (!$instanceId) {
                $log[] = "Zone $zoneId (\"{$zone->get_zone_name()}\"): add_shipping_method('free_shipping') returned nothing - failed.";
                continue;
            }
            $saved = update_option('woocommerce_free_shipping_' . $instanceId . '_settings', [
                'title' => 'Standard Shipping',
                'requires' => '',
                'enabled' => 'yes',
            ]);
            $log[] = "Zone $zoneId (\"{$zone->get_zone_name()}\"): added Free Shipping, instance $instanceId, settings saved=" . ($saved ? 'yes' : 'no (already matched? or save failed)');
        }
    } catch (\Throwable $e) {
        $log[] = 'Exception: ' . $e->getMessage();
    }
    update_option('aswb_shipping_provision_log', $log);
}

// ── Configuration ────────────────────────────────────────────────────────────
// API key and allowed origin are editable under Settings -> AutoSync Woo Connect
// in wp-admin (see the settings page below) - no code edit/re-upload needed to
// change deployments, just the two things every install actually differs on.
define('ASWB_AUTOSYNC_API_BASE', 'https://api.autosyncstudio.com');

// The last-resort deposit percentage, used only when autosyncadmin's own
// value cannot be read. Defined up here rather than beside the deposit code
// because aswb_fee_settings() and aswb_deposit_pct() both reference it from
// further up the file, and relying on call-order for that is the kind of
// thing that passes every check and then fails once at runtime.
define('ASWB_DEPOSIT_PCT', 25);

function aswb_get_api_key() {
    return get_option('aswb_autosync_api_key', 'MFCtst');
}

function aswb_get_allowed_origin() {
    return get_option('aswb_allowed_origin', 'https://devcore.autosynccorp.com');
}

// ── Settings page: Settings -> AutoSync Woo Connect ─────────────────────────
// Page slug ('aswb-settings') is left as-is - it's an internal identifier,
// not user-visible, and changing it isn't a cosmetic change (see below).
add_action('admin_menu', function () {
    add_options_page('AutoSync Woo Connect', 'AutoSync Woo Connect', 'manage_options', 'aswb-settings', 'aswb_render_settings_page');
});

add_action('admin_init', function () {
    register_setting('aswb_settings', 'aswb_autosync_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('aswb_settings', 'aswb_allowed_origin', ['sanitize_callback' => function ($v) { return rtrim(trim($v), '/'); }]);
    register_setting('aswb_settings', 'aswb_core_site_url', [
        'sanitize_callback' => function ($v) {
            delete_transient('aswb_fee_settings_live'); // force a fresh fetch next time, don't serve a stale cache against a newly-changed URL
            return rtrim(trim($v), '/');
        },
    ]);
    register_setting('aswb_settings', 'aswb_fee_settings', ['sanitize_callback' => 'aswb_sanitize_fee_settings']);
    register_setting('aswb_settings', 'aswb_disable_gutenberg', ['sanitize_callback' => function ($v) { return $v ? '1' : '0'; }]);
});

// Off by default - only disables the block editor (posts/pages, and the
// widgets screen) if a client explicitly opts in on the settings page below.
// Doesn't need the separate Classic Editor plugin - these are the same two
// core WordPress filters that plugin itself uses under the hood. Safe with
// this site's headless setup specifically: the REST API always returns
// content.rendered (fully-resolved HTML), regardless of which editor wrote
// it, so the frontend this content actually displays on is never affected -
// this only changes the wp-admin writing experience.
add_action('init', function () {
    if (!get_option('aswb_disable_gutenberg')) return;
    add_filter('use_block_editor_for_post_type', '__return_false');
    add_filter('use_widgets_block_editor', '__return_false');
});

// Every site's fee amounts/rules differ - same reasoning as the API key/
// origin above, extended to cover the numbers that used to be hardcoded PHP
// constants (and could silently drift out of sync with autosyncadmin's Fees
// & Shipping card, which drives the exact same values on the Medusa side).
function aswb_sanitize_fee_settings($raw) {
    $raw = is_array($raw) ? $raw : [];
    $overrides = [];
    foreach (explode("\n", $raw['salesTaxStateOverridesText'] ?? '') as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = explode(':', $line, 2);
        if (count($parts) === 2 && trim($parts[0]) !== '') {
            $overrides[strtoupper(trim($parts[0]))] = (float) trim($parts[1]);
        }
    }
    return [
        'mountBalanceEnabled' => !empty($raw['mountBalanceEnabled']),
        'mountBalanceAmount' => (float) ($raw['mountBalanceAmount'] ?? 0),
        'mountBalanceWaiver' => sanitize_text_field($raw['mountBalanceWaiver'] ?? 'never'),
        'disposalEnabled' => !empty($raw['disposalEnabled']),
        'disposalAmount' => (float) ($raw['disposalAmount'] ?? 0),
        'disposalWaiver' => sanitize_text_field($raw['disposalWaiver'] ?? 'never'),
        'shippingEnabled' => !empty($raw['shippingEnabled']),
        'shippingAmount' => (float) ($raw['shippingAmount'] ?? 0),
        'shippingWaiver' => sanitize_text_field($raw['shippingWaiver'] ?? 'never'),
        'freeSetSize' => (float) ($raw['freeSetSize'] ?? 4),
        'salesTaxEnabled' => !empty($raw['salesTaxEnabled']),
        'salesTaxDefaultRate' => (float) ($raw['salesTaxDefaultRate'] ?? 0),
        'salesTaxStateOverrides' => $overrides,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// WordPress content cache: purge when content changes
//
// The storefront reads this site's REST API server-side on every request and
// caches nothing of its own. Despite that, a published post could take more than
// 15 minutes to appear in /blog/ and sitemap.xml, and a trashed one kept being
// served for 6+ minutes. The cache is SiteGround's Dynamic Cache, on THIS host:
// the REST endpoints answer with no Cache-Control header at all and carry
// X-Proxy-Cache-Info, so an intermediary is free to hold them.
//
// Why SG's own purge was not already covering it: Supercacher::purge_rest_cache()
// returns early unless the `siteground_optimizer_purge_rest_cache` option is
// enabled, so on a default install the REST namespace is never purged even though
// page caches are. That is exactly the reported split - a new PAGE appeared at
// once while a new POST never did. Calling purge_cache_request() against
// get_rest_url() ourselves does not depend on that option being found and turned
// on by hand.

const ASWB_PURGE_POST_TYPES = ['post', 'page'];

// Which mechanism this site will actually use. Returned rather than assumed so
// the settings screen can state it: a fallback nobody can see the status of is
// indistinguishable from one that is not working.
function aswb_cache_purge_method() {
    if (function_exists('sg_cachepress_purge_cache')) return 'sg-helper';
    if (class_exists('\SiteGround_Optimizer\Supercacher\Supercacher')) return 'sg-class';
    return 'headers-only';
}

function aswb_purge_wp_content_cache() {
    // Once per request is enough - a single save can fire save_post plus a status
    // transition, and each purge is an HTTP request of its own.
    static $done = false;
    if ($done) return;
    $done = true;

    // Object caches (Memcached, Redis) sit in front of everything else, so this
    // runs whatever the host cache turns out to be.
    if (function_exists('wp_cache_flush')) wp_cache_flush();

    $method = aswb_cache_purge_method();
    $restUrl = function_exists('get_rest_url') ? get_rest_url() : '';

    if ($method === 'sg-helper') {
        // The documented public API, global and kept for backward compatibility.
        // Purged twice on purpose: the REST namespace is what the storefront
        // reads, and the site root is what a human visiting wp-admin expects.
        if ($restUrl !== '') sg_cachepress_purge_cache($restUrl);
        sg_cachepress_purge_cache();
    } elseif ($method === 'sg-class') {
        $sc = '\SiteGround_Optimizer\Supercacher\Supercacher';
        if ($restUrl !== '') call_user_func([$sc, 'purge_cache_request'], $restUrl, true);
        call_user_func([$sc, 'purge_cache']);
    }
    // 'headers-only' needs nothing here: aswb_rest_no_cache_headers() below stops
    // the responses being cacheable in the first place.

    do_action('aswb_purged_wp_content_cache', $method);
}

// save_post fires for autosaves, revisions and every custom post type; without
// these guards a draft autosave every 60 seconds would purge the whole site.
function aswb_purge_on_save($postId, $post = null) {
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) return;
    $type = $post ? $post->post_type : get_post_type($postId);
    if (!in_array($type, ASWB_PURGE_POST_TYPES, true)) return;
    aswb_purge_wp_content_cache();
}

function aswb_purge_on_transition($new, $old, $post) {
    if (!$post || !in_array($post->post_type, ASWB_PURGE_POST_TYPES, true)) return;
    if ($new === $old) return;
    // Covers publish, unpublish, schedule->publish and trash in one hook - a
    // scheduled post goes live with no save_post from a human at all.
    aswb_purge_wp_content_cache();
}

function aswb_purge_on_delete($postId) {
    if (!in_array(get_post_type($postId), ASWB_PURGE_POST_TYPES, true)) return;
    aswb_purge_wp_content_cache();
}

add_action('save_post', 'aswb_purge_on_save', 20, 2);
add_action('transition_post_status', 'aswb_purge_on_transition', 20, 3);
add_action('trashed_post', 'aswb_purge_on_delete', 20, 1);
add_action('untrashed_post', 'aswb_purge_on_delete', 20, 1);
// before_delete_post rather than deleted_post: the post type is still readable.
add_action('before_delete_post', 'aswb_purge_on_delete', 20, 1);

// The fallback, and a belt-and-braces measure even where SG is present: tell
// every intermediary not to hold the routes the storefront reads. Without this a
// host with no purge API of ours would stay stale until its own TTL expired.
function aswb_rest_no_cache_headers($result, $server, $request) {
    if (!is_object($request) || !method_exists($request, 'get_route')) return $result;
    // Only the storefront's own reads. Blanketing every route would also strip
    // caching from WooCommerce's Store API, which is hot during checkout.
    if (!preg_match('#^/wp/v2/(posts|pages|media|categories|tags)\b#', $request->get_route())) {
        return $result;
    }
    if (is_object($result) && method_exists($result, 'header')) {
        $result->header('Cache-Control', 'no-cache, must-revalidate, max-age=0');
        $result->header('Expires', 'Wed, 11 Jan 1984 05:00:00 GMT');
    }
    return $result;
}
add_filter('rest_post_dispatch', 'aswb_rest_no_cache_headers', 10, 3);

function aswb_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    ?>
    <div class="wrap">
      <h1>AutoSync Woo Connect</h1>
      <p>Must match this deployment's frontend exactly - <code>window.AUTOSYNC_CONFIG.apiKey</code> for the API key, and the real customer-facing origin for the allowed origin (e.g. <code>http://localhost:8080</code> while testing locally, the real production domain once deployed).</p>
      <form method="post" action="options.php">
        <?php settings_fields('aswb_settings'); ?>
        <table class="form-table">
          <tr>
            <th><label for="aswb_autosync_api_key">AutoSync API Key</label></th>
            <td><input type="text" id="aswb_autosync_api_key" name="aswb_autosync_api_key" value="<?php echo esc_attr(aswb_get_api_key()); ?>" class="regular-text"></td>
          </tr>
          <tr>
            <th><label for="aswb_allowed_origin">Allowed Frontend Origin</label></th>
            <td><input type="text" id="aswb_allowed_origin" name="aswb_allowed_origin" value="<?php echo esc_attr(aswb_get_allowed_origin()); ?>" class="regular-text" placeholder="https://www.example.com"></td>
          </tr>
          <tr>
            <th><label for="aswb_core_site_url">Core Site URL</label></th>
            <td>
              <input type="text" id="aswb_core_site_url" name="aswb_core_site_url" value="<?php echo esc_attr(get_option('aswb_core_site_url', '')); ?>" class="regular-text" placeholder="https://devcore.autosynccorp.com">
              <p class="description">The core site's own URL (not this WordPress site). When set, fee/shipping/tax values below are fetched live from <code>{this URL}/fee-config.php</code> and cached for 10 minutes - <code>autosyncadmin</code> becomes the real source of truth. Leave blank to always use the values below directly.</p>
            </td>
          </tr>
          <tr>
            <th>WordPress cache</th>
            <td>
              <?php
              $aswbMethod = aswb_cache_purge_method();
              $aswbLabels = [
                  'sg-helper'    => ['SiteGround Optimizer <code>sg_cachepress_purge_cache()</code>', '#1e7e34'],
                  'sg-class'     => ['SiteGround Optimizer <code>Supercacher</code> class', '#1e7e34'],
                  'headers-only' => ['No host purge API found - headers only', '#8a6d00'],
              ];
              [$aswbLabel, $aswbColour] = $aswbLabels[$aswbMethod];
              ?>
              <strong style="color:<?php echo esc_attr($aswbColour); ?>"><?php echo wp_kses_post($aswbLabel); ?></strong>
              <p class="description">
                Publishing, updating, trashing, restoring or deleting a post or page purges the cache,
                so the storefront's blog list, pages and <code>sitemap.xml</code> update immediately
                instead of serving content that has already changed.
                <?php if ($aswbMethod === 'headers-only'): ?>
                  This site has no purge API this plugin recognises, so it relies entirely on sending
                  <code>Cache-Control: no-cache</code> on the REST routes the storefront reads. That works,
                  but only for caches that honour the header.
                <?php endif; ?>
              </p>
              <?php
              // SG purges its own REST cache only when this option is on, which is
              // why a new PAGE could appear instantly while a new POST did not. We
              // purge the REST namespace directly and do not depend on it - but it
              // is worth showing, because it explains the symptom.
              if ($aswbMethod !== 'headers-only' && class_exists('\SiteGround_Optimizer\Options\Options')) {
                  $aswbRestOpt = (bool) get_option('siteground_optimizer_purge_rest_cache', 0);
                  echo '<p class="description">SiteGround\'s own REST-cache purging is <strong>'
                     . ($aswbRestOpt ? 'on' : 'off')
                     . '</strong>. This plugin purges the REST namespace itself either way, so this is '
                     . 'informational: with it off, SiteGround alone would leave the storefront reading '
                     . 'stale posts.</p>';
              }
              ?>
              <p class="description">
                <code>Cache-Control: no-cache</code> is also sent on <code>/wp/v2/posts</code>,
                <code>pages</code>, <code>media</code>, <code>categories</code> and <code>tags</code> -
                and deliberately NOT on WooCommerce's Store API, which is hot during checkout.
              </p>
            </td>
          </tr>
          <tr>
            <th>Editor</th>
            <td>
              <input type="hidden" name="aswb_disable_gutenberg" value="0">
              <label><input type="checkbox" id="aswb_disable_gutenberg" name="aswb_disable_gutenberg" value="1" <?php checked(get_option('aswb_disable_gutenberg')); ?>> Disable the block editor (Gutenberg) - use the Classic Editor instead</label>
              <p class="description">Applies to posts, pages, and the Widgets screen. No separate plugin needed. Safe with this site's headless setup either way - the content this WordPress instance actually publishes to the storefront is always fully-rendered HTML from the REST API, regardless of which editor wrote it, so this only changes the writing experience in wp-admin.</p>
            </td>
          </tr>
        </table>

        <h2>Fees &amp; Shipping <span style="font-weight:normal; font-size:13px; color:#666;">(read-only - source of truth is <code>autosyncadmin</code>)</span></h2>
        <p>Shown here for visibility only. Edit these in <code>autosyncadmin</code>'s "Fees &amp; Shipping" card - this plugin only ever reads them (live from Core Site URL above, falling back to the last-saved copy below if that's blank or unreachable). Disabled fields aren't submitted, so clicking "Save Changes" never touches these.</p>
        <?php $fees = aswb_fee_settings(); $waiverModes = ['never' => 'Always charge', 'joint' => 'Waive for a full package', 'independent' => 'Waive per category independently', 'always' => 'Always free']; ?>
        <table class="form-table aswb-readonly-fees">
          <tr>
            <th>Checkout mode</th>
            <td>
              <select disabled>
                <?php foreach (['both' => 'Both - install or ship', 'ship' => 'Shipping only', 'install' => 'Install only'] as $k => $l): ?>
                  <option value="<?php echo esc_attr($k); ?>" <?php selected(aswb_store_mode(), $k); ?>><?php echo esc_html($l); ?></option>
                <?php endforeach; ?>
              </select>
              &nbsp; <span style="color:#666;">A mode this store does not offer is rejected, whatever the browser sends.</span>
            </td>
          </tr>
          <tr>
            <th>Deposit at checkout</th>
            <td>
              <input type="text" disabled value="<?php echo esc_attr(aswb_deposit_pct()); ?>" size="4">%
              &nbsp; <span style="color:#666;">Install-mode card orders only. Ignored when Shipping only.</span>
            </td>
          </tr>
          <tr>
            <th>Mount &amp; Balance</th>
            <td>
              <label><input type="checkbox" disabled <?php checked($fees['mountBalanceEnabled']); ?>> Enabled</label>
              &nbsp; $<input type="text" disabled value="<?php echo esc_attr($fees['mountBalanceAmount']); ?>" size="4"> per item
              &nbsp; <select disabled><?php foreach ($waiverModes as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($fees['mountBalanceWaiver'], $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>
            </td>
          </tr>
          <tr>
            <th>Tire Disposal</th>
            <td>
              <label><input type="checkbox" disabled <?php checked($fees['disposalEnabled']); ?>> Enabled</label>
              &nbsp; $<input type="text" disabled value="<?php echo esc_attr($fees['disposalAmount']); ?>" size="4"> per tire
              &nbsp; <select disabled><?php foreach ($waiverModes as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($fees['disposalWaiver'], $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>
            </td>
          </tr>
          <tr>
            <th>Shipping</th>
            <td>
              <label><input type="checkbox" disabled <?php checked($fees['shippingEnabled']); ?>> Enabled</label>
              &nbsp; $<input type="text" disabled value="<?php echo esc_attr($fees['shippingAmount']); ?>" size="4"> per item
              &nbsp; <select disabled><?php foreach ($waiverModes as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($fees['shippingWaiver'], $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>
            </td>
          </tr>
          <tr>
            <th><label for="aswb_free_set_size">Free Set Size</label></th>
            <td><input type="text" id="aswb_free_set_size" disabled value="<?php echo esc_attr($fees['freeSetSize']); ?>" size="4"></td>
          </tr>
          <tr>
            <th>Sales Tax</th>
            <td>
              <label><input type="checkbox" disabled <?php checked($fees['salesTaxEnabled']); ?>> Enabled</label>
              &nbsp; Default rate: <input type="text" disabled value="<?php echo esc_attr($fees['salesTaxDefaultRate']); ?>" size="4">%
            </td>
          </tr>
          <tr>
            <th><label for="aswb_state_overrides">State Overrides</label></th>
            <td>
              <textarea id="aswb_state_overrides" disabled rows="4" class="regular-text" placeholder="CA:7.25&#10;NY:8"><?php
                foreach ($fees['salesTaxStateOverrides'] as $st => $rate) echo esc_textarea("$st:$rate") . "\n";
              ?></textarea>
              <p class="description">One per line, <code>STATE:RATE</code> - e.g. <code>CA:7.25</code>. Only add a line for states that differ from the default rate above.</p>
            </td>
          </tr>
        </table>
        <style>.aswb-readonly-fees input:disabled, .aswb-readonly-fees select:disabled, .aswb-readonly-fees textarea:disabled { background: #f0f0f1; color: #555; opacity: 1; }</style>
        <?php submit_button(); ?>
      </form>

      <hr>
      <h2>Shipping Method Provisioning</h2>
      <p>Checkout requires a real shipping rate on any zone that needs shipping. This runs automatically once, but you can re-run it manually here (safe - it always skips a zone that already has a method).</p>
      <?php if (isset($_GET['aswb_ran'])): ?>
        <div class="notice notice-info"><p>Ran. See the log below.</p></div>
      <?php endif; ?>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="aswb_run_shipping_provisioning">
        <?php wp_nonce_field('aswb_run_shipping_provisioning'); ?>
        <?php submit_button('Run Shipping Provisioning Now', 'secondary'); ?>
      </form>
      <?php $log = get_option('aswb_shipping_provision_log'); if ($log): ?>
        <p><strong>Last run result:</strong></p>
        <ul style="list-style:disc; margin-left:20px;">
          <?php foreach ($log as $line): ?><li><?php echo esc_html($line); ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <hr>
      <h2>Price Verification Debug Log <span style="font-weight:normal; font-size:13px; color:#666;">(temporary - tracking down a real mispricing incident)</span></h2>
      <p>Every cart/checkout price calculation logs one row per AutoSync line item here (newest first, capped at 60). If a line item is ever missing its AutoSync metadata, it shows up as <code>no_autosync_metadata</code> instead of <code>priced</code> - that's the case that can silently charge the generic product's raw placeholder price.</p>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:10px;">
        <input type="hidden" name="action" value="aswb_clear_price_debug_log">
        <?php wp_nonce_field('aswb_clear_price_debug_log'); ?>
        <?php submit_button('Clear Log', 'secondary', 'submit', false); ?>
      </form>
      <?php $priceLog = get_option('aswb_price_debug_log', []); if ($priceLog): ?>
        <table class="widefat striped" style="max-width:1400px;">
          <thead><tr><th>Time</th><th>Run</th><th>Event</th><th>Product ID</th><th>Type</th><th>Brand</th><th>SKU</th><th>Price set</th><th>Other fields</th></tr></thead>
          <tbody>
            <?php $knownKeys = ['time', 'run', 'event', 'product_id', 'type', 'brand', 'sku', 'price_set']; ?>
            <?php foreach ($priceLog as $row): ?>
              <tr>
                <td><?php echo esc_html($row['time'] ?? ''); ?></td>
                <td><?php echo esc_html($row['run'] ?? ''); ?></td>
                <td><?php echo esc_html($row['event'] ?? ''); ?></td>
                <td><?php echo esc_html($row['product_id'] ?? ''); ?></td>
                <td><?php echo esc_html($row['type'] ?? ''); ?></td>
                <td><?php echo esc_html($row['brand'] ?? ''); ?></td>
                <td><?php echo esc_html($row['sku'] ?? ''); ?></td>
                <td><?php echo isset($row['price_set']) ? esc_html('$' . number_format((float) $row['price_set'], 2)) : ''; ?></td>
                <td style="font-family:monospace; font-size:11px; white-space:pre-wrap;"><?php
                    $extra = array_diff_key($row, array_flip($knownKeys));
                    echo $extra ? esc_html(wp_json_encode($extra)) : '';
                ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php else: ?>
        <p><em>No entries yet - the log fills in as carts get calculated.</em></p>
      <?php endif; ?>
    </div>
    <?php
}

add_action('admin_post_aswb_clear_price_debug_log', function () {
    check_admin_referer('aswb_clear_price_debug_log');
    delete_option('aswb_price_debug_log');
    wp_safe_redirect(add_query_arg('aswb_cleared', '1', admin_url('options-general.php?page=aswb-settings')));
    exit;
});

// The generic hidden WooCommerce products created for this deployment. Only
// Wheel/Tire are used as real cart items - Disposal/Mount & Balance/Sales Tax
// are computed as WooCommerce "fees" instead (see aswb_apply_fees below;
// shipping is a real shipping line, not a fee), not
// cart items, so they don't need product IDs here even though matching hidden
// products exist in the store (harmless, just unused by this mechanism).
define('ASWB_PRODUCT_WHEEL', 14307);
define('ASWB_PRODUCT_TIRE', 14308);

// Fee business rules - mirrors checkout/index.html's computeQtyFee logic
// exactly. autosyncadmin (on the core site) is the single source of truth -
// this fetches the live values from fee-config.php on every call (cached
// briefly so a cart calculation never waits on a slow/down request), and only
// falls back to the locally-saved copy (editable under Settings -> AutoSync
// Woo Connect, below) if the core site is unreachable. The local copy is a safety
// net, not a second real source - keep it roughly in sync manually, but it
// only ever matters when the fetch itself fails.
function aswb_fee_settings() {
    $fallback = get_option('aswb_fee_settings', [
        'mountBalanceEnabled' => true, 'mountBalanceAmount' => 25, 'mountBalanceWaiver' => 'independent',
        'disposalEnabled' => true, 'disposalAmount' => 3, 'disposalWaiver' => 'joint',
        'shippingEnabled' => true, 'shippingAmount' => 50, 'shippingWaiver' => 'independent',
        'freeSetSize' => 4,
        'salesTaxEnabled' => true, 'salesTaxDefaultRate' => 6,
        'salesTaxStateOverrides' => [], // ['CA' => 7.25, ...] - uppercase state keys
        // Permissive on purpose: if the core site is unreachable, or is still
        // running a fee-config.php that predates these keys, the plugin must
        // behave exactly as it did before rather than start refusing orders.
        'checkoutModes' => 'both', 'depositPct' => ASWB_DEPOSIT_PCT,
    ]);

    $coreUrl = rtrim(get_option('aswb_core_site_url', ''), '/');
    if ($coreUrl === '') return $fallback;

    $cached = get_transient('aswb_fee_settings_live');
    if ($cached !== false) return $cached;

    $url = $coreUrl . '/fee-config.php?' . http_build_query(['key' => aswb_get_api_key()]);
    $response = wp_remote_get($url, ['timeout' => 5]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return $fallback; // core site unreachable/misconfigured - don't cache a failure, just use the fallback for this one calculation
    }
    $live = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($live) || !isset($live['mountBalanceAmount'])) return $fallback;

    set_transient('aswb_fee_settings_live', $live, 10 * MINUTE_IN_SECONDS);
    aswb_bust_shipping_cache_if_pricing_changed($live);
    return $live;
}

// Only the inputs aswb_shipping_amount() actually uses, normalised, so that
// "12" and 12 are the same thing and a poll that fetched identical settings
// does not look like a change. A signature that is noisy would recalculate
// every cart's shipping on every ten-minute poll forever.
function aswb_shipping_pricing_signature($settings) {
    return wp_json_encode(array(
        'enabled' => !empty($settings['shippingEnabled']),
        'amount'  => (float) (isset($settings['shippingAmount']) ? $settings['shippingAmount'] : 0),
        'waiver'  => isset($settings['shippingWaiver']) ? (string) $settings['shippingWaiver'] : '',
        'freeSet' => (float) (isset($settings['freeSetSize']) ? $settings['freeSetSize'] : 0),
    ));
}

// WooCommerce caches calculated shipping rates in the CUSTOMER'S SESSION, under
// shipping_for_package_<n>, and only recalculates when the package hash changes
// (WC_Shipping::calculate_shipping_for_package). That hash is
// md5( wp_json_encode($package) . WC_Cache_Helper::get_transient_version('shipping') ) -
// the items, the destination, and a global version string. Editing a fee
// changes NONE of them, so a cart that already exists keeps quoting the old
// shipping cost indefinitely, the storefront's total guard refuses to pay, and
// reloading does not help because a reload reuses the same session. The only
// thing that fixed it was clearing the cart token, i.e. a new session.
//
// Regenerating that transient version changes the hash for EVERY session at
// once, which is exactly the reach this needs: one write, every open cart
// recalculates on its next request.
//
// aswb_price_shipping_rates() was never wrong. It just stopped being called.
function aswb_bust_shipping_cache_if_pricing_changed($live) {
    $sig  = aswb_shipping_pricing_signature($live);
    $prev = get_option('aswb_shipping_pricing_sig', null);

    // First fetch on this install: record it, bust nothing. There is no stale
    // rate to clear yet, and a needless global invalidation on activation
    // would make every open cart recalculate for no reason.
    if ($prev === null) {
        update_option('aswb_shipping_pricing_sig', $sig, false);
        return;
    }
    if ($prev === $sig) return;

    update_option('aswb_shipping_pricing_sig', $sig, false);
    if (class_exists('WC_Cache_Helper')) {
        WC_Cache_Helper::get_transient_version('shipping', true);
    }
}

// The storefront's own business name, from autosyncadmin via fee-config.php,
// falling back to this WordPress site's title. Never a literal - this plugin
// ships to every client, so a name baked in here would be someone else's.
// Returns '' when neither is set, and every caller must handle that rather
// than substituting a placeholder.
function aswb_business_name() {
    $fees = aswb_fee_settings();
    $n = isset($fees['businessName']) ? trim((string) $fees['businessName']) : '';
    if ($n !== '') return $n;
    return trim((string) get_bloginfo('name'));
}

// Resolve the install location the customer picked. The browser sends an id;
// the record itself comes from autosyncadmin, same trust model as the fee
// amounts. Returns null when it cannot be resolved - an unknown id is a
// missing location, never a reason to fall back to some other shop's address.
function aswb_resolve_location($id) {
    $id = trim((string) $id);
    $fees = aswb_fee_settings();
    $rows = (isset($fees['locations']) && is_array($fees['locations'])) ? $fees['locations'] : [];
    if (!$rows) return null;
    if ($id !== '') {
        foreach ($rows as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) return $row;
        }
        return null;
    }
    // A single-location store whose checkout never sent an id still has exactly
    // one possible answer. Two or more and we genuinely do not know.
    return count($rows) === 1 && is_array($rows[0]) ? $rows[0] : null;
}

// One formatter for a stored location, so the email, the order totals and the
// admin screen can never drift apart. Returns [] when there is nothing real to
// print - an empty location is data, not a reason to print anything at all.
function aswb_location_lines($loc) {
    if (!is_array($loc)) return [];
    $out = [];
    $name = trim((string) ($loc['name'] ?? ''));
    if ($name !== '') $out[] = $name;
    $street = trim((string) ($loc['addr'] ?? ''));
    if ($street !== '') $out[] = $street;
    $city = trim((string) ($loc['city'] ?? ''));
    $state = trim((string) ($loc['state'] ?? ''));
    $zip = trim((string) ($loc['zip'] ?? ''));
    $line = trim($city . (($city !== '' && $state !== '') ? ', ' : '') . $state);
    $line = trim($line . ($zip !== '' ? ' ' . $zip : ''));
    if ($line !== '') $out[] = $line;
    $phone = trim((string) ($loc['phone'] ?? ''));
    if ($phone !== '') $out[] = $phone;
    return $out;
}

// The install location recorded on an order at checkout time, so an email sent
// later never depends on a session that is long gone.
function aswb_order_location($order) {
    if (!($order instanceof WC_Order)) return null;
    $loc = $order->get_meta('_autosync_install_location');
    return is_array($loc) && $loc ? $loc : null;
}

function aswb_order_is_install($order) {
    return ($order instanceof WC_Order) && $order->get_meta('_autosync_mode') === 'install';
}

// ── The store's own rules, which the client does not get a vote on ─────────
// The mode decides whether an order pays a deposit and whether shipping is
// charged, so it is worth as much money as the prices themselves - and it was
// the one such input still taken from the browser. A ship-only store can now
// never price an order as an install, whatever arrives over the Store API and
// whatever a stale session is still holding.
function aswb_store_mode() {
    $fees = aswb_fee_settings();
    $m = isset($fees['checkoutModes']) ? $fees['checkoutModes'] : 'both';
    return in_array($m, ['both', 'ship', 'install'], true) ? $m : 'both';
}

// The mode this request is actually allowed to use. Call this everywhere the
// mode is read - clamping only where the session is SET would still let a
// value stored before a mode change survive in an open cart.
function aswb_effective_mode() {
    $store = aswb_store_mode();
    if ($store === 'ship' || $store === 'install') return $store;
    // 'both' - the client chooses, and install stays the default it has always
    // been for a session that never said.
    $m = WC()->session ? WC()->session->get('autosync_mode', 'install') : 'install';
    return $m === 'ship' ? 'ship' : 'install';
}

// autosyncadmin owns the percentage; ASWB_DEPOSIT_PCT is only the floor under
// an unreachable core site. Without this the storefront could advertise 40%
// and Stripe would charge 25%.
function aswb_deposit_pct() {
    $fees = aswb_fee_settings();
    $p = isset($fees['depositPct']) ? (float) $fees['depositPct'] : 0;
    return ($p > 0 && $p <= 100) ? $p : ASWB_DEPOSIT_PCT;
}

// ── CORS: let the headless frontend call the Store API cross-origin ─────────
// WooCommerce 9.8+ already exposes the Cart-Token response header for CORS
// automatically - this only handles the base Access-Control-Allow-Origin
// permission, which WordPress's default REST CORS behavior doesn't reliably
// cover for the Store API's specific needs (custom headers, credentials).
add_filter('rest_pre_serve_request', function ($served, $result, $request) {
    aswb_maybe_send_cors_headers($request->get_route());
    return $served;
}, 10, 3);

add_action('init', function () {
    $isOptions = ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS';
    $isStoreApi = strpos($_SERVER['REQUEST_URI'] ?? '', '/wp-json/wc/store/') !== false;
    if ($isOptions && $isStoreApi) {
        aswb_maybe_send_cors_headers($_SERVER['REQUEST_URI']);
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        status_header(200);
        exit;
    }
});

// ── Expose the real AutoSync item as clean structured JSON per cart item ────
// woocommerce_get_item_data (further down) already shows this as human-
// readable strings for the cart/checkout page's own display - this is the
// same data again, but as real JSON under item.extensions.autosync, for the
// frontend to rebuild its own cart state from without parsing display text.
add_action('woocommerce_blocks_loaded', function () {
    if (!function_exists('woocommerce_store_api_register_endpoint_data')) return;
    if (!class_exists('\Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema')) return;
    woocommerce_store_api_register_endpoint_data([
        'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
        'namespace' => 'autosync',
        'data_callback' => function ($cart_item) {
            return $cart_item['autosync'] ?? null;
        },
        'schema_callback' => function () {
            return [
                'type' => ['type' => ['string', 'null']],
                'sku' => ['type' => ['string', 'null']],
                'brand' => ['type' => ['string', 'null']],
                'name' => ['type' => ['string', 'null']],
                'size' => ['type' => ['string', 'null']],
                'vehicle' => ['type' => ['string', 'null']],
                'image' => ['type' => ['string', 'null']],
            ];
        },
        'schema_type' => ARRAY_A,
    ]);
});

// ── Receive delivery mode + resolved state from the frontend ────────────────
// The frontend calls the Store API's blocks-provided extensionCartUpdate():
//   extensionCartUpdate({ namespace: 'autosync-fees', data: { mode: 'ship', state: 'MI' } })
// which POSTs to /wp-json/wc/store/v1/cart/extensions - mirrors exactly what
// checkout/index.html already computes today (mode from the install/ship
// toggle, state from shipAddr.state or the picked-up-from location's state).
add_action('woocommerce_blocks_loaded', function () {
    if (!function_exists('woocommerce_store_api_register_update_callback')) return;
    woocommerce_store_api_register_update_callback([
        'namespace' => 'autosync-fees',
        'callback' => function ($data) {
            // Recorded, not obeyed: every read goes through aswb_effective_mode(),
            // which clamps this to what the store actually offers.
            if (isset($data['mode']) && in_array($data['mode'], ['install', 'ship'], true)) {
                WC()->session->set('autosync_mode', sanitize_text_field($data['mode']));
            }
            // 'state' is still accepted and deliberately ignored. The checkout
            // sends it, and an older cached checkout will keep sending it, but
            // nothing reads it any more: the tax state is resolved server-side
            // by aswb_taxable_state(). It was trusted once and charged a
            // Nevada customer California tax - see that function.
            // WHICH shop the customer picked. An id only - the name, address and
            // phone that end up on the order are looked up server-side from
            // autosyncadmin's own locations list (aswb_resolve_location), so a raw
            // API call cannot write an address of its own onto an order.
            if (array_key_exists('location_id', $data)) {
                WC()->session->set('autosync_location_id', sanitize_text_field((string) $data['location_id']));
            }
            // Deliberately no depositPct here - eligibility and the actual
            // percentage charged are decided entirely server-side (see
            // ASWB_DEPOSIT_PCT below), never accepted from the client. A raw
            // API call must not be able to influence what gets charged.
        },
    ]);
});

// ── Apply Mount & Balance / Disposal / Shipping / Sales Tax as WooCommerce
// "fees" - not cart items. Fees are the native mechanism for a dynamically
// computed charge with no product behind it (no fragile add/remove/update of
// a fake cart item needed); this hook re-runs on every totals calculation, so
// there's nothing to keep in sync as the cart's real tire/wheel qty changes.
// How many tires and wheels are in this cart. Items without our own metadata
// are not ours to charge fees on and are skipped.
function aswb_cart_quantities($cart) {
    $tireQty = 0;
    $wheelQty = 0;
    foreach ($cart->get_cart() as $item) {
        $as = $item['autosync'] ?? null;
        if (!$as) continue;
        if ($as['type'] === 'tire') $tireQty += $item['quantity'];
        if ($as['type'] === 'wheel') $wheelQty += $item['quantity'];
    }
    return [$tireQty, $wheelQty];
}

// Mirrors checkout/index.php's computeQtyFee() exactly - see that file's
// comment for what each waiverMode/applyTo combination means.
function aswb_qty_fee($enabled, $amount, $waiverMode, $applyTo, $applies, $tireQty, $wheelQty, $freeSetSize) {
    if (!$enabled || !$applies || $waiverMode === 'always') return 0;
    $isPackage = $tireQty >= $freeSetSize && $wheelQty >= $freeSetSize;
    if ($waiverMode === 'independent') {
        if ($applyTo === 'both') {
            return ($tireQty >= $freeSetSize ? 0 : $tireQty * $amount) + ($wheelQty >= $freeSetSize ? 0 : $wheelQty * $amount);
        }
        $qty = $applyTo === 'tire' ? $tireQty : $wheelQty;
        return $qty >= $freeSetSize ? 0 : $qty * $amount;
    }
    $qty = $applyTo === 'tire' ? $tireQty : ($applyTo === 'wheel' ? $wheelQty : ($tireQty + $wheelQty));
    if ($waiverMode === 'joint') return $isPackage ? 0 : $qty * $amount;
    return $qty * $amount; // 'never'
}

// What shipping costs this cart - $0 unless the order is actually being
// shipped. Called from the shipping-rate filter, which runs BEFORE fees, so
// this has to be computable on its own rather than read back from them.
function aswb_shipping_amount($cart) {
    $fees = aswb_fee_settings();
    list($tireQty, $wheelQty) = aswb_cart_quantities($cart);
    return aswb_qty_fee(
        $fees['shippingEnabled'], (float) $fees['shippingAmount'], $fees['shippingWaiver'],
        'both', aswb_effective_mode() === 'ship',
        $tireQty, $wheelQty, (float) $fees['freeSetSize']
    );
}

// ── Shipping is a shipping line, not a fee ─────────────────────────────────
// Priced onto the rate the order actually uses. As a fee it summed into the
// right total but printed as "Fees $73.49 / Shipping $0.00" in wp-admin and in
// the customer's email, with the $0 coming from the placeholder method above.
add_filter('woocommerce_package_rates', 'aswb_price_shipping_rates', 100, 2);
function aswb_price_shipping_rates($rates, $package) {
    if (!WC()->cart) return $rates;
    $amount = aswb_shipping_amount(WC()->cart);
    $mode = aswb_effective_mode();
    foreach ($rates as $rate) {
        $rate->set_cost($amount);
        // Our own flat Sales Tax fee is the only tax on these orders - every
        // fee is added non-taxable for the same reason - so the rate must not
        // pick up WooCommerce's tax engine either.
        $rate->set_taxes([]);
        if ($mode === 'install') {
            // Nothing ships on an install order, so the method's own name
            // ("Standard Shipping") is not merely redundant, it is wrong - the
            // same reasoning that renamed "Shipping: Shipping" in 0.9.0.
            // The rate is relabelled rather than removed: the checkout requires
            // a rate to EXIST at all (checkout/index.php throws "No shipping
            // method configured on the WooCommerce site" the moment the list
            // comes back empty), so suppressing the package would break install
            // checkout rather than tidy an order.
            $business = aswb_business_name();
            $rate->set_label(apply_filters(
                'aswb_install_shipping_label',
                $business !== '' ? 'Install at ' . $business : 'Install in store',
                $rate,
                $package
            ));
            // ...and deliberately no "Items:" meta below: a list of what is in
            // the box only means something when there is a box.
            continue;
        }
        if ($amount > 0) {
            // 0.9.0 set this to "Shipping". The order email prints the method
            // name under its own "Shipping:" heading, so it read
            // "Shipping: Shipping". Only the auto-provisioned Free Shipping
            // method is renamed now - its name is actively wrong once it has
            // a cost - while a method the store owner named themselves is
            // left alone, because WooCommerce > Settings > Shipping is where
            // they expect to control that text.
            //
            // A delivery promise ("3-5 business days") belongs in that method
            // title, per store. It must never be baked in here, where it
            // would ship to every other client as a claim about a service
            // they may not offer.
            $label = trim((string) $rate->get_label());
            if ($label === '' || stripos($label, 'free shipping') !== false) {
                $rate->set_label(apply_filters('aswb_shipping_label', 'Standard shipping', $rate, $package));
            }
        }
        // WooCommerce builds the rate's "Items" meta from each line's PRODUCT
        // name, which here is the generic placeholder, so the shipping line on
        // the order read "Autosync Tires &times; 4, Autosync Wheels &times; 1".
        // Rebuild it from the real AutoSync items - the same names the order
        // lines themselves carry. The rate's meta is where this lives: it is
        // copied onto the shipping order item later, so fixing it here fixes
        // the cart, the checkout, the order and the emails in one place.
        if (method_exists($rate, 'add_meta_data')) {
            $names = [];
            foreach ((array) ($package['contents'] ?? []) as $ci) {
                $as = $ci['autosync'] ?? null;
                $nm = $as ? aswb_line_item_name($as) : '';
                if ($nm === '' && isset($ci['data']) && is_object($ci['data'])
                    && method_exists($ci['data'], 'get_name')) {
                    $nm = (string) $ci['data']->get_name();
                }
                if ($nm === '') continue;
                $names[] = $nm . ' &times; ' . (int) ($ci['quantity'] ?? 0);
            }
            if ($names) {
                $rate->add_meta_data(__('Items', 'woocommerce'), implode(', ', $names));
            }
        }
    }
    return $rates;
}

// WooCommerce caches calculated rates against a hash of the package, and the
// package has no idea the checkout mode exists - so a cart that switched
// install <-> ship would keep being served the previous mode's price. Putting
// the mode into the package puts it into the hash.
add_filter('woocommerce_cart_shipping_packages', 'aswb_mode_in_shipping_package', 10, 1);
function aswb_mode_in_shipping_package($packages) {
    $mode = aswb_effective_mode();
    foreach ($packages as $i => $package) {
        $packages[$i]['autosync_mode'] = $mode;
    }
    return $packages;
}

// ── US state codes, and everything a human might write instead ────────────
// The rate is chosen by an EXACT match against 2-letter codes, so anything
// else - "California", "Calif.", "ca " - matches no override row and silently
// takes the DEFAULT rate. On a client whose only real rate lives in an
// override, that default is 0%.
//
// This is the PHP twin of normalizeState() in js/setup.js and the two tables
// have to stay in step, which is why both are generated from one list of
// names rather than two hand-written lists of codes. The storefront's State
// box is now a <select> and cannot produce a bad value, but this form is not
// the only way a state reaches an order: a Woo-side admin order, a returning
// customer's saved address and the plugin's own fallback settings textarea
// (which has no 2-character limit) all bypass it.
function aswb_us_states() {
    return [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
        'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut',
        'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida',
        'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois',
        'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky',
        'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
        'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana',
        'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire',
        'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio',
        'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania',
        'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont',
        'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia',
        'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        'AS' => 'American Samoa', 'GU' => 'Guam',
        'MP' => 'Northern Mariana Islands', 'PR' => 'Puerto Rico',
        'VI' => 'U.S. Virgin Islands',
        'AA' => 'Armed Forces (AA)', 'AE' => 'Armed Forces (AE)',
        'AP' => 'Armed Forces (AP)',
    ];
}

// A 2-letter US state code, or '' when the input names no state we know.
// '' is deliberate: it is the same answer an empty box gives - "not told yet" -
// and it takes the default rate rather than guessing.
function aswb_normalize_state($raw) {
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (aswb_us_states() as $code => $name) {
            $map[$code] = $code;
            $map[preg_replace('/[^A-Z]/', '', strtoupper($name))] = $code;
        }
        // "Washington DC" strips to WASHINGTONDC, which would otherwise miss
        // entirely - and must NOT be allowed to fall back to WASHINGTON (WA).
        $map['WASHINGTONDC'] = 'DC';
        $map += [
            'CALIF' => 'CA', 'CAL' => 'CA', 'ALA' => 'AL', 'ARIZ' => 'AZ',
            'ARK' => 'AR', 'COLO' => 'CO', 'CONN' => 'CT', 'DEL' => 'DE',
            'FLA' => 'FL', 'ILL' => 'IL', 'IND' => 'IN', 'KAN' => 'KS',
            'KANS' => 'KS', 'MASS' => 'MA', 'MICH' => 'MI', 'MINN' => 'MN',
            'MISS' => 'MS', 'MONT' => 'MT', 'NEB' => 'NE', 'NEBR' => 'NE',
            'NEV' => 'NV', 'OKLA' => 'OK', 'ORE' => 'OR', 'OREG' => 'OR',
            'PENN' => 'PA', 'PENNA' => 'PA', 'TENN' => 'TN', 'WASH' => 'WA',
            'WISC' => 'WI', 'WIS' => 'WI', 'WYO' => 'WY', 'WVA' => 'WV',
            'NDAK' => 'ND', 'SDAK' => 'SD',
        ];
    }
    $k = preg_replace('/[^A-Z]/', '', strtoupper((string) $raw));
    return ($k !== '' && isset($map[$k])) ? $map[$k] : '';
}

// ── The state that decides the sales tax, resolved server-side ────────────
// This used to be whatever the browser POSTed to /cart/extensions, and that
// is how a Nevada order came to be charged 7.25% California tax: the
// storefront pre-filled its own shop state into a shipping form that stays
// hidden while "Same as billing" is ticked, then sent it. The frontend bug is
// fixed, but a session value written by a client call was never a fact about
// the order, and a cached older checkout would still send the old one.
//
// Both answers are already on the server without having to ask for them:
//   ship    - the customer's shipping address. The checkout sets it through
//             /cart/update-customer one call BEFORE it sends the fee context,
//             so it is present and correct by the time fees are calculated.
//   install - the shop the customer picked, looked up from autosyncadmin's own
//             list by id, exactly as aswb_record_mode_on_order stamps it on
//             the order.
// Neither can be steered by a crafted API call, which is the rule the deposit
// percentage and the store address already follow.
function aswb_taxable_state($mode) {
    if ($mode === 'install') {
        $id = WC()->session ? (string) WC()->session->get('autosync_location_id', '') : '';
        $loc = aswb_resolve_location($id);
        return $loc ? aswb_normalize_state($loc['state'] ?? '') : '';
    }
    if (!WC()->customer) return '';
    $state = (string) WC()->customer->get_shipping_state();
    // A store configured to ship to the billing address only never populates
    // the shipping fields; that order still ships somewhere real.
    if (trim($state) === '') $state = (string) WC()->customer->get_billing_state();
    return aswb_normalize_state($state);
}

// ── An install order that cannot say which shop it is for is refused ──────
// Same rule as the price check: stop rather than guess. An unidentified shop
// used to fall through to the DEFAULT tax rate and an order with no
// _autosync_install_location on it - so nobody could tell where to fit the
// tires, and the tax was whatever the default happened to be. Both are
// silent, which is the property that made the same-as-billing bug expensive.
//
// Three ways it can happen, all refused:
//   - two or more shops and no location_id in the session. This is the real
//     one: `origin/master`'s js/cart.js does not send location_id at all (it
//     arrived in 093f75b, dev only), so a site deployed from master pairs an
//     old checkout with this plugin and lands exactly here.
//   - a location_id that matches no shop (a stale cart, a renamed shop).
//   - install offered with no shops configured at all.
// One shop and no id is NOT an error - there is only one possible answer, and
// aswb_resolve_location() already returns it.
//
// WHY THIS HOOK, and why the flag: woocommerce_store_api_cart_errors is the
// Store API's own "refuse this cart" mechanism - CartController::validate_cart()
// throws InvalidCartException/409 if any error is added (checked against
// WooCommerce's own source, not recalled). But validate_cart() is not unique to
// checkout, and aswb_effective_mode() DEFAULTS to install for a session that
// has not said - so hooking it unguarded would 409 the cart page of any
// multi-shop site before the customer had chosen anything at all.
// woocommerce_store_api_checkout_update_customer_from_request fires exactly
// once, inside the checkout POST, immediately before that validate_cart() call
// - so the flag it sets is what confines this to a real attempt to pay.
add_action('woocommerce_store_api_checkout_update_customer_from_request', 'aswb_mark_checkout_request', 10, 2);
function aswb_mark_checkout_request($customer, $request) {
    $GLOBALS['aswb_is_checkout_request'] = true;
}

add_action('woocommerce_store_api_cart_errors', 'aswb_block_unresolved_install', 10, 2);
function aswb_block_unresolved_install($errors, $cart) {
    if (empty($GLOBALS['aswb_is_checkout_request'])) return;
    if (!($errors instanceof WP_Error)) return;
    if (aswb_effective_mode() !== 'install') return;

    $id = WC()->session ? (string) WC()->session->get('autosync_location_id', '') : '';
    if (aswb_resolve_location($id)) return;

    $fees = aswb_fee_settings();
    $rows = (isset($fees['locations']) && is_array($fees['locations'])) ? $fees['locations'] : [];
    if (!$rows) {
        // The client has not set up any shops. The customer cannot fix this and
        // should not be told to try.
        $errors->add('aswb_no_install_locations',
            'Installation is not available right now. Please choose shipping instead, or contact us.');
        return;
    }
    $errors->add('aswb_install_location_unresolved',
        'We could not tell which of our locations this installation is for. '
        . 'Please go back, choose your install location, and try again.');
}

// -- A SHIPPED order to a state this client does not ship to is refused -----
// The storefront already disables Pay for this, with the client's own message
// beside the State box. This is the half that cannot be skipped: a stale tab,
// a cached older checkout, or a direct call to the Store API all bypass the
// browser, and "the frontend checks it" has never been a reason not to.
//
// WHY NOT WOOCOMMERCE SHIPPING ZONES, which is the obvious way to do this:
// two reasons, both found by reading this file.
//
//   1. aswb_provision_shipping_methods() above walks EVERY zone, zone 0
//      included, and adds an enabled Free Shipping method to any zone that
//      has none. A zone-based area block works by creating exactly that
//      state - no method outside the area - so the plugin's own repair tool
//      is built to undo it. It runs on activation and from a button on the
//      settings page, so it would be undone at an unpredictable moment.
//   2. An install order needs a shipping rate to exist at all (see
//      aswb_price_shipping_rates and the note on it): the checkout throws if
//      the rate list comes back empty, for BOTH modes. It survives a
//      state-limited zone today only because the storefront sends the SHOP's
//      address on an install order - so a client whose shop sits outside
//      their own ship-to list would lose install checkout entirely.
//
// Refusing here instead leaves every zone exactly as the client set it up,
// cannot break install, and is reversible by clearing one field in
// autosyncadmin.
//
// INERT BY DEFAULT, and that matters more here than anywhere else in this
// file: a plugin release reaches every site at once. aswb_ship_area_states()
// returns an empty list for a site that never set an area, for a core site
// still serving a fee-config.php that predates the key, and for a core site
// that is unreachable (the fallback option has no such key either). All three
// mean "ships everywhere", which is what every site did before this existed.
function aswb_ship_area_states() {
    $fees = aswb_fee_settings();
    $raw = isset($fees['shipAreaStates']) ? $fees['shipAreaStates'] : [];
    if (!is_array($raw)) $raw = explode(',', (string) $raw);
    $out = [];
    foreach ($raw as $v) {
        $c = aswb_normalize_state($v);
        if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
    }
    return $out;
}

// The states as a human list: "California", "California and Nevada",
// "California, Nevada and Oregon". The PHP twin of shipAreaNames() in
// js/setup.js, built from aswb_us_states() so a name here can never
// disagree with the name the storefront prints.
function aswb_ship_area_names($area) {
    $table = aswb_us_states();
    $names = [];
    foreach ($area as $c) $names[] = isset($table[$c]) ? $table[$c] : $c;
    $n = count($names);
    if ($n === 0) return '';
    if ($n === 1) return $names[0];
    return implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[$n - 1];
}

// TRANSCRIBED LOGIC - the PHP twin of shipAreaFill() in js/setup.js, which
// has a pointer back to this function. Editing one without the other is
// how 0.10.18 shipped: the storefront substituted {states} and the server
// refusal did not, so a blocked customer read the literal text
// "We only ship to {states}." The two must fill the same tokens the same
// way, because they render the SAME client-authored message - the one in
// autosyncadmin's Shipping Area card.
//
// Blank means the built-in wording, exactly like every checkoutText field.
// An unknown token resolves to '' rather than being left on screen as raw
// braces, which is also what the JS does.
//
// {business} is read straight off the fee-config payload, NOT through
// aswb_business_name(), even though every other plugin-side message uses
// that helper. The helper falls back to the WordPress site title, and the
// JS twin falls back to nothing - so on a site with no businessName the
// checkout panel and this refusal would print two different sentences from
// one template. Matching the JS exactly is worth more here than matching
// the plugin's other messages: this is the half the customer reads second.
function aswb_ship_area_fill($txt, $builtIn, $area) {
    $s = is_string($txt) ? trim($txt) : '';
    if ($s === '') $s = $builtIn;
    $fees = aswb_fee_settings();
    $v = [
        'states'   => aswb_ship_area_names($area),
        'business' => isset($fees['businessName']) ? (string) $fees['businessName'] : '',
    ];
    return preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', function ($m) use ($v) {
        return isset($v[$m[1]]) ? (string) $v[$m[1]] : '';
    }, (string) $s);
}

add_action('woocommerce_store_api_cart_errors', 'aswb_block_out_of_shipping_area', 10, 2);
function aswb_block_out_of_shipping_area($errors, $cart) {
    // Same guard as the install check above, and for the same reason:
    // validate_cart() is not unique to checkout, and 409-ing a cart page
    // because the customer has not typed an address yet would be worse than
    // the problem being solved.
    if (empty($GLOBALS['aswb_is_checkout_request'])) return;
    if (!($errors instanceof WP_Error)) return;

    // INSTALL IS NEVER LIMITED. The car comes to the shop.
    if (aswb_effective_mode() !== 'ship') return;

    $area = aswb_ship_area_states();
    if (!$area) return; // no area set - ships everywhere, as before

    // aswb_taxable_state('ship') is the customer's own shipping address with
    // the billing address as its fallback, resolved server-side and not
    // steerable by a crafted call - the same value the sales tax goes
    // through. Reusing it is the point: an order cannot be taxed as one state
    // and area-checked as another.
    $state = aswb_taxable_state('ship');

    // A state we cannot read is NOT refused. The address validation
    // WooCommerce already runs is the right place to catch an unusable
    // address, and turning "we could not parse this" into "we do not deliver
    // here" would be a confident, wrong answer.
    if ($state === '' || in_array($state, $area, true)) return;

    // The client's message is a TEMPLATE, not finished copy - the same
    // string the storefront panel renders, with the same {states} and
    // {business} tokens in it. It has to be filled here too; printing it
    // raw was the 0.10.18 bug.
    //
    // The built-in names the customer's own state as well, which the
    // storefront's built-in cannot do - the page is telling a browser it
    // will not be able to pay, this is telling a customer their order was
    // refused, and naming the state is the difference between the two.
    $fees = aswb_fee_settings();
    $builtIn = 'We are not able to ship to ' . $state . '. We currently ship to '
             . '{states} only. You can still choose installation at our shop, or contact us.';
    $raw = isset($fees['shipAreaMessage']) ? $fees['shipAreaMessage'] : '';
    $msg = aswb_ship_area_fill($raw, $builtIn, $area);
    // A template whose every token is empty fills to nothing, and an error
    // with no text refuses the order without saying why. autosyncadmin will
    // not save a blank message while an area is set, but the plugin is not
    // the thing enforcing that, so it does not get to assume it.
    if (trim($msg) === '') $msg = aswb_ship_area_fill('', $builtIn, $area);
    $errors->add('aswb_out_of_shipping_area', $msg);
}

add_action('woocommerce_cart_calculate_fees', 'aswb_apply_fees', 10, 1);
function aswb_apply_fees($cart) {
    if (is_admin() && !defined('DOING_AJAX')) return;

    $mode = aswb_effective_mode();
    $state = aswb_taxable_state($mode);

    list($tireQty, $wheelQty) = aswb_cart_quantities($cart);

    $fees = aswb_fee_settings();
    $freeSetSize = (float) $fees['freeSetSize'];

    // Mount & Balance / Disposal are pickup-only services - unconditionally $0
    // for ship-mode regardless of waiverMode, same rule as the frontend.
    $mount = aswb_qty_fee($fees['mountBalanceEnabled'], (float) $fees['mountBalanceAmount'], $fees['mountBalanceWaiver'], 'both', $mode !== 'ship', $tireQty, $wheelQty, $freeSetSize);
    $disposal = aswb_qty_fee($fees['disposalEnabled'], (float) $fees['disposalAmount'], $fees['disposalWaiver'], 'tire', $mode !== 'ship', $tireQty, $wheelQty, $freeSetSize);
    // Shipping is deliberately absent here: it is a shipping line now, priced
    // in aswb_price_shipping_rates. Adding it as a fee as well would charge twice.

    // Each fee is added non-taxable - sales tax below is our own flat-rate line,
    // not WooCommerce's tax engine, so these shouldn't also get taxed by it.
    if ($mount > 0) $cart->add_fee('Mount & Balance', $mount, false);
    if ($disposal > 0) $cart->add_fee('Tire Disposal', $disposal, false);

    if ($fees['salesTaxEnabled']) {
        $subtotal = $cart->get_subtotal();
        // The override keys are typed by a human too - autosyncadmin's State
        // box, or the plugin's own settings textarea, which has no length
        // limit at all - so both sides of the comparison are normalised, not
        // just the one coming from the order. A key we cannot read normalises
        // to '' and is skipped rather than matching an unknown state.
        $rate = (float) $fees['salesTaxDefaultRate'];
        foreach (($fees['salesTaxStateOverrides'] ?: []) as $key => $pct) {
            if ($state !== '' && aswb_normalize_state($key) === $state) {
                $rate = (float) $pct;
                break;
            }
        }
        $tax = round($subtotal * ($rate / 100), 2);
        if ($tax > 0) $cart->add_fee('Sales Tax', $tax, false);
    }
}

// ── Deposit checkout: parent (full-value) order + child (deposit) order ────
// "Install at Your Tire Shop" promises "25% today, rest at install" (matches
// the existing Medusa checkout's real deposit charge). WooCommerce assumes
// order total == amount charged, so simply filtering the Stripe charge
// amount on a full-value order would leave Woo's own refund button, sales
// reports, and payment reconciliation believing the full amount was
// collected. Instead: the customer's real order (parent) keeps its full
// total untouched; a second, internal child order carrying only the
// deposit amount is what Stripe actually charges. Reviewed and revised
// twice against real WooCommerce/Store API source before building - see
// project memory for the full design discussion.
//
// Percentage/eligibility are decided ENTIRELY here, never trusted from the
// frontend - a raw API call cannot influence what gets charged. The
// percentage itself now comes from autosyncadmin via aswb_deposit_pct();
// ASWB_DEPOSIT_PCT (defined near the top, since functions above this point
// reference it) is only the floor under an unreachable core site.

// ── Expose deposit info to the frontend for DISPLAY only (never authoritative
// for charging) - same mechanism already used for per-item autosync data,
// just registered on the cart schema instead of the per-item schema.
add_action('woocommerce_blocks_loaded', function () {
    if (!function_exists('woocommerce_store_api_register_endpoint_data')) return;
    if (!class_exists('\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema')) return;
    woocommerce_store_api_register_endpoint_data([
        'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
        'namespace' => 'autosync_deposit',
        'data_callback' => function () {
            // Only 'install' vs 'ship' is known at cart stage (WooCommerce mode
            // only ever offers card/stripe_cc for this cart module - see
            // checkout/index.html's payment-method gating), so mode alone is a
            // sufficient eligibility proxy for display purposes here.
            $mode = aswb_effective_mode();
            $eligible = $mode === 'install';
            $pct = aswb_deposit_pct();
            $fullTotal = (float) WC()->cart->get_total('edit');
            $due = $eligible ? round($fullTotal * ($pct / 100), 2) : $fullTotal;
            return [
                'eligible' => $eligible,
                'percentage' => $eligible ? $pct : 100,
                'full_total' => $fullTotal,
                'due_today' => $due,
                'balance_due' => round($fullTotal - $due, 2),
            ];
        },
        'schema_callback' => function () {
            return [
                'eligible' => ['type' => 'boolean'],
                'percentage' => ['type' => 'number'],
                'full_total' => ['type' => 'number'],
                'due_today' => ['type' => 'number'],
                'balance_due' => ['type' => 'number'],
            ];
        },
        'schema_type' => ARRAY_A,
    ]);
});

// ── Priority 5 (before Stripe, which hooks the same action at priority 10 -
// confirmed directly against the installed woo-stripe-payment plugin's own
// source): prepare the deposit child order and swap PaymentContext to it.
// PaymentContext::set_order() only changes what THIS context points to -
// Checkout.php builds its API response from its own separate $this->order
// property (confirmed against WooCommerce core source), which still refers
// to the parent - so the "order" field in the checkout response stays the
// parent automatically, with no extra code needed for that part.
add_action('woocommerce_rest_checkout_process_payment_with_context', 'aswb_prepare_deposit_child', 5, 2);
function aswb_prepare_deposit_child($context, &$result) {
    $parent = $context->order;
    if (!($parent instanceof WC_Order)) return;

    $mode = aswb_effective_mode();
    // $context->payment_method is WooCommerce's own authoritative record of the
    // chosen gateway - never a frontend-supplied label.
    $eligible = ($mode === 'install') && ($context->payment_method === 'stripe_cc');
    if (!$eligible) return;

    $depositAmount = round((float) $parent->get_total() * (aswb_deposit_pct() / 100), 2);

    // Idempotent: a retry (double-click, network retry, a prior failed
    // attempt) reuses the existing pending/failed child instead of creating
    // a new one every time - Store API supports retrying a checkout order.
    $childId = (int) $parent->get_meta('_autosync_deposit_order_id');
    $child = $childId ? wc_get_order($childId) : false;
    if (!$child || !$child->has_status(['pending', 'failed'])) {
        $child = new WC_Order();
        $child->set_parent_id($parent->get_id());
        $child->set_customer_id($parent->get_customer_id());
        $child->set_currency($parent->get_currency());
        foreach (['first_name', 'last_name', 'email', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'] as $f) {
            $getter = 'get_billing_' . $f;
            $setter = 'set_billing_' . $f;
            $child->$setter($parent->$getter());
        }
        $child->set_payment_method($context->payment_method);
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $child->set_payment_method_title(isset($gateways[$context->payment_method]) ? $gateways[$context->payment_method]->get_title() : $context->payment_method);
        // Carried over so the deposit is not a fraud-screening blind spot: the
        // Stripe gateway builds its metadata from the order it is handed, and
        // reads ip_address straight off it (confirmed in Payment Plugins
        // 4.0.19, abstract-wc-stripe-payment.php::add_order_metadata), so a
        // child with no IP sent Stripe an empty one on every install deposit.
        // The user agent is copied for WooCommerce's own record only - the
        // gateway takes the one it puts in Stripe from $_SERVER, not the order.
        $child->set_customer_ip_address($parent->get_customer_ip_address());
        $child->set_customer_user_agent($parent->get_customer_user_agent());
        $child->update_meta_data('_autosync_deposit_payment', 'yes');
        $child->update_meta_data('_autosync_parent_order_id', $parent->get_id());

        // A real fee line, not a bare set_total() - keeps the child a
        // coherent order for admin inspection/refunds, and deliberately NOT
        // attached to the generic Wheel/Tire products so it can never affect
        // their stock or sales reporting.
        $fee = new WC_Order_Item_Fee();
        $fee->set_name(aswb_deposit_pct() . '% Deposit for Order #' . $parent->get_order_number());
        $fee->set_amount($depositAmount);
        $fee->set_total($depositAmount);
        $fee->set_tax_status('none');
        $child->add_item($fee);
        $child->calculate_totals(false);
        $child->set_status('pending');
        $child->save();

        $parent->update_meta_data('_autosync_deposit_order_id', $child->get_id());
        $parent->update_meta_data('_autosync_full_total', (float) $parent->get_total());
        $parent->update_meta_data('_autosync_deposit_amount', $depositAmount);
        // Stored per order: the percentage can change later, and a past order's
        // summary must keep describing what was actually charged.
        $parent->update_meta_data('_autosync_deposit_pct', aswb_deposit_pct());
        $parent->update_meta_data('_autosync_balance_due', round((float) $parent->get_total() - $depositAmount, 2));
        $parent->save();
    }

    $context->set_order($child);
}

// ── What Stripe is told about a deposit payment ───────────────────────────
// Stripe is handed the CHILD order by set_order() above, so without these it
// describes the payment by the child's number - "Order 36" for what the
// customer, their email and every staff lookup call #35 - and lists no
// products, because the child deliberately carries a fee line instead of the
// real items. Both were found in the sandbox.
//
// Fixed at the gateway's filters rather than by changing the child, because
// the child's shape is deliberate: a second order carrying the real Wheel and
// Tire products would count the same goods as sold twice in WooCommerce's
// stock and sales reporting. Stripe gets the detail; WooCommerce keeps one
// order per sale.
//
// Both hooks were read out of the installed version (Payment Plugins for
// Stripe WooCommerce 4.0.19), not taken from its documentation, which lists
// neither one's parameters:
//   includes/class-wc-stripe-payment-intent.php:249
//     apply_filters('wc_stripe_payment_intent_args', $args, $order, $this)
//   includes/abstract/abstract-wc-stripe-payment.php:251
//     apply_filters('wc_stripe_order_meta_data', $meta_data, $order)
function aswb_deposit_parent($order) {
    if (!($order instanceof WC_Order)) return null;
    if ($order->get_meta('_autosync_deposit_payment') !== 'yes') return null;
    $parentId = (int) $order->get_meta('_autosync_parent_order_id');
    if (!$parentId) return null;
    $parent = wc_get_order($parentId);
    return ($parent instanceof WC_Order) ? $parent : null;
}

// ── What Stripe is told was bought ────────────────────────────
// The gateway writes "Order 39 from <site>" and stops, so nothing in Stripe
// ever named the goods - and Stripe is where a dispute is argued, built from
// the PaymentIntent rather than from WooCommerce. The description now carries
// the order number and every line on the order:
//
//   Order 39 – Fuel Assault - 20x10 ×4, Venom Power Terra Hunter R/T+ - 285/55R20 ×4
//
// A deposit is paid by a CHILD order whose only line is the deposit fee, so
// those list the PARENT's items - the child has nothing to name.
//
// LENGTH. Stripe does not document a maximum for PaymentIntent.description;
// the API reference calls it only "an arbitrary string". 1000 is the figure in
// common use and what was asked for. The failure mode is worth being exact
// about: an over-long value is a parameter_invalid_string_length error, which
// does not shorten the description - it FAILS THE PAYMENT. So the cap is
// enforced here rather than hoped for, and it is filterable so a site that
// ever hits a lower real limit can drop it without waiting for a release.
function aswb_stripe_desc_max() {
    return max(80, (int) apply_filters('aswb_stripe_description_max', 1000));
}

// Stripe counts characters, not bytes, and both the separator and the × are
// multibyte. mbstring is near-universal but not guaranteed, hence the guards.
function aswb_str_len($s) {
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function aswb_str_cut($s, $len) {
    return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
}

// Decode entities, strip tags, flatten whitespace. Used on both halves of a
// line now, so it is worth naming once.
function aswb_clean_text($s) {
    $s = wp_specialchars_decode(wp_strip_all_tags((string) $s), ENT_QUOTES);
    // /u returns null on invalid UTF-8 rather than throwing, which would
    // silently blank a real product name. Keep the original if it fails.
    $flat = preg_replace('/\s+/u', ' ', $s);
    if ($flat !== null) $s = $flat;
    return trim($s);
}

// The part number comes off the line's own meta, under the exact label added
// in woocommerce_checkout_create_order_line_item below - so it is the same
// string the customer's email and the admin order screen print, not a second
// derivation of it. Orders placed before 0.10.0 carry the older
// 'AutoSync Part Number' label and a pending one of those can still be paid,
// so both are read.
function aswb_item_part_number($item) {
    foreach (array('Part Number', 'AutoSync Part Number') as $label) {
        $pn = aswb_clean_text($item->get_meta($label));
        if ($pn !== '') return $pn;
    }
    return '';
}

// One entry per line item, in the order they sit on the order:
//
//   Fuel Assault - 20x10 (PN D54620009846) ×4
//
// get_name() is deliberately the source: it is the name already printed on the
// customer's email, the admin order screen and the invoice (aswb_line_item_name
// builds it, appending the size), so the Stripe record matches the paperwork a
// chargeback would be argued with. Shipping and fees are not line_item, so the
// deposit fee and the install/shipping charge stay out of the list.
function aswb_stripe_item_list($order) {
    $out = array();
    foreach ($order->get_items('line_item') as $item) {
        $name = aswb_clean_text($item->get_name());
        $pn   = aswb_item_part_number($item);
        // A line with neither is not nameable; a line with only one of them
        // is still a real line and gets named by whichever it has.
        if ($name === '' && $pn === '') continue;
        if ($name === '') {
            $label = 'PN ' . $pn;
        } elseif ($pn === '') {
            $label = $name;
        } else {
            $label = $name . ' (PN ' . $pn . ')';
        }
        $qty = (int) $item->get_quantity();
        $out[] = ($qty > 0) ? $label . ' ×' . $qty : $label;
    }
    return $out;
}
function aswb_stripe_description($prefix, $order) {
    $items = aswb_stripe_item_list($order);
    if (!$items) return '';
    $max  = aswb_stripe_desc_max();
    $full = $prefix . ' – ' . implode(', ', $items);
    if (aswb_str_len($full) <= $max) return $full;

    // Over the cap. Drop whole items from the end and say how many went,
    // rather than cutting a product name in half: half a name reads as a
    // different product, while "+3 more" at least tells the reader the list is
    // not everything. Order is preserved rather than cherry-picking whatever
    // happens to fit.
    $total = count($items);
    $kept  = array();
    foreach ($items as $one) {
        $try  = array_merge($kept, array($one));
        $cand = $prefix . ' – ' . implode(', ', $try) . sprintf(' +%d more', $total - count($try));
        if (aswb_str_len($cand) > $max) break;
        $kept = $try;
    }
    // A single item longer than the whole budget: keep the number, which is
    // the one thing staff search on.
    if (!$kept) return aswb_str_cut($prefix, $max);
    return $prefix . ' – ' . implode(', ', $kept) . sprintf(' +%d more', $total - count($kept));
}

add_filter('wc_stripe_payment_intent_args', 'aswb_stripe_payment_description', 10, 2);
function aswb_stripe_payment_description($args, $order) {
    if (!($order instanceof WC_Order)) return $args;
    $parent = aswb_deposit_parent($order);
    $source = $parent ? $parent : $order;
    // "(deposit)" is the only thing marking this apart from a full payment, and
    // the number is the PARENT's - the one the customer and staff both use.
    $prefix = 'Order ' . $source->get_order_number() . ($parent ? ' (deposit)' : '');
    $desc   = aswb_stripe_description($prefix, $source);
    if ($desc !== '') {
        $args['description'] = $desc;
    } elseif ($parent) {
        // Nothing nameable to list, but the child's number is still the wrong
        // one to report, so the parent's still has to replace it.
        $args['description'] = $prefix . ' from ' . wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }
    // An ordinary order with no nameable lines keeps the gateway's own text.
    return $args;
}

add_filter('wc_stripe_order_meta_data', 'aswb_stripe_deposit_metadata', 10, 2);
function aswb_stripe_deposit_metadata($meta, $order) {
    $parent = aswb_deposit_parent($order);
    if (!$parent) return $meta;
    $meta['parent_order_id']     = $parent->get_id();
    $meta['parent_order_number'] = $parent->get_order_number();

    // Keyed item_1, item_2... and NOT the gateway's own 'product_<product_id>'
    // on purpose: every wheel on this site is the same generic WooCommerce
    // product and every tire the other (wooWheelProductId/wooTireProductId in
    // js/config.js), so two wheel lines - a staggered front/rear set is exactly
    // that - share a product id and collapse to a single key, losing a line.
    // That collision is the gateway's own code and is left alone here; it is
    // written up in duetasks as its own decision.
    $i = 0;
    foreach ($parent->get_items('line_item') as $item) {
        // Stripe caps metadata at 50 entries, keys at 40 chars, values at 500.
        if (count($meta) >= 50) break;
        $i++;
        $meta['item_' . $i] = substr(sprintf('%s x %s', $item->get_name(), $item->get_quantity()), 0, 500);
    }
    return $meta;
}

// ── Priority 20 (after Stripe has processed the child at priority 10): the
// customer-facing frontend lives on a different (sub)domain than this
// WooCommerce install, so the customer must never be sent to WooCommerce's
// own order-received page - only to our own headless confirmation route,
// using the PARENT order's id/key.
// Priority 1000, not 20: stripe_cc is a classic WC_Payment_Gateway, so
// WooCommerce core itself runs it through its own "Legacy" compatibility
// bridge (Automattic\WooCommerce\StoreApi\Legacy::process_legacy_payment),
// registered on this SAME action at priority 999 - confirmed directly
// against WooCommerce core source. That bridge unconditionally overwrites
// redirect_url from the gateway's own return value AFTER running, which
// silently clobbered this fix when it ran at priority 20. Must run later.
add_action('woocommerce_rest_checkout_process_payment_with_context', 'aswb_fix_deposit_redirect', 1000, 2);
function aswb_fix_deposit_redirect($context, &$result) {
    $child = $context->order;
    if (!($child instanceof WC_Order) || $child->get_meta('_autosync_deposit_payment') !== 'yes') return;
    $parentId = (int) $child->get_meta('_autosync_parent_order_id');
    $parent = $parentId ? wc_get_order($parentId) : false;
    if (!$parent) return;
    $frontendUrl = rtrim(aswb_get_allowed_origin(), '/');
    if ($frontendUrl && method_exists($result, 'set_redirect_url')) {
        $result->set_redirect_url($frontendUrl . '/checkout/?confirmed=1&order=' . $parent->get_id() . '&key=' . $parent->get_order_key());
    }
}

// ── Authoritative parent sync - independent of the checkout request itself,
// so 3DS/webhook-delayed completions are handled the same as the synchronous
// path. Stock reservation and coupon holds happen against the PARENT at
// checkout time (confirmed against WooCommerce core - Checkout.php reserves
// stock/holds coupons on $this->order before payment ever runs), but the
// CHILD is what receives payment_complete() - so finalize both explicitly on
// the parent here. Both helper functions already no-op safely on their own
// (wc_reduce_stock_levels skips non-stock-managed products entirely -
// intentional for the generic Wheel/Tire placeholders, whose real inventory
// lives in AutoSync, not WooCommerce; wc_update_coupon_usage_counts has its
// own recorded-usage guard) - no extra idempotency needed here.
add_action('woocommerce_payment_complete', 'aswb_sync_parent_on_deposit_paid', 20, 1);
function aswb_sync_parent_on_deposit_paid($order_id) {
    $child = wc_get_order($order_id);
    if (!$child || $child->get_meta('_autosync_deposit_payment') !== 'yes') return;
    $parentId = (int) $child->get_meta('_autosync_parent_order_id');
    $parent = $parentId ? wc_get_order($parentId) : false;
    if (!$parent) return;

    wc_reduce_stock_levels($parent->get_id());
    wc_update_coupon_usage_counts($parent->get_id());

    // Never $parent->payment_complete() - that records a payment date/
    // transaction and pushes toward Woo's normal "fully paid" semantics,
    // which is wrong here: only the child actually collected money.
    if (!$parent->has_status('aswb-deposit-paid')) {
        $parent->update_status('aswb-deposit-paid', '');
    }
    // WooCommerce binds every transactional email to a fixed list of status
    // TRANSITIONS, not to a status: WC_Email_New_Order's constructor hooks
    // exactly nine, all of them ending in processing/completed/on-hold (read
    // off core, not remembered). pending -> aswb-deposit-paid is in none of
    // them, so until 0.10.4 an install order told nobody - not the shop, not
    // the customer - while a ship order mailed both. Trigger them by hand.
    $mailer = function_exists('WC') ? WC()->mailer() : null;
    $mails = $mailer ? $mailer->get_emails() : [];
    if (isset($mails['WC_Email_New_Order'])) {
        // Safe to reach twice: core keeps its own _new_order_email_sent guard,
        // and a 3DS return and a webhook can both land here for one payment.
        $mails['WC_Email_New_Order']->trigger($parent->get_id(), $parent);
    }
    if (isset($mails['ASWB_Email_Customer_Deposit'])) {
        $mails['ASWB_Email_Customer_Deposit']->trigger($parent->get_id(), $parent);
    }

    $parent->add_order_note(sprintf(
        'Deposit checkout: $%s charged via Stripe (Order #%s). $%s balance due at install - collect separately, this plugin does not charge it automatically.',
        number_format((float) $parent->get_meta('_autosync_deposit_amount'), 2),
        $child->get_order_number(),
        number_format((float) $parent->get_meta('_autosync_balance_due'), 2)
    ));
}

// ── Register the "Deposit Paid" order status - a real, dedicated status
// rather than repurposing an existing one, so it's never confused with a
// fully-paid order in the orders list, reports, or automation.
add_action('init', function () {
    register_post_status('wc-aswb-deposit-paid', [
        'label' => 'Deposit Paid',
        'public' => false,
        'exclude_from_search' => false,
        'show_in_admin_all_list' => true,
        'show_in_admin_status_list' => true,
        'label_count' => ['Deposit Paid <span class="count">(%s)</span>', 'Deposit Paid <span class="count">(%s)</span>'],
    ]);
});
add_filter('wc_order_statuses', function ($statuses) {
    $statuses['wc-aswb-deposit-paid'] = 'Deposit Paid';
    return $statuses;
});

// ── Deposit child orders are an internal payment/accounting artifact, not
// something a customer should ever see - hide from My Account order history
// and skip customer-facing notification emails. Fully visible to staff in
// wp-admin (Orders list, refunds) for audit purposes.
add_filter('woocommerce_my_account_my_orders_query', function ($args) {
    $args['meta_query'] = $args['meta_query'] ?? [];
    $args['meta_query'][] = ['key' => '_autosync_deposit_payment', 'compare' => 'NOT EXISTS'];
    return $args;
});
foreach (['new_order', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_invoice', 'aswb_customer_deposit'] as $aswbEmailId) {
    add_filter("woocommerce_email_enabled_{$aswbEmailId}", function ($enabled, $order) {
        if ($order instanceof WC_Order && $order->get_meta('_autosync_deposit_payment') === 'yes') return false;
        return $enabled;
    }, 10, 2);
}

// ── Also exclude deposit child orders from the DEFAULT wp-admin Orders list -
// staff work with one real order (the parent); the child stays a real,
// fully accessible WooCommerce order (Stripe transaction/refund record,
// direct URL, linked from the parent's own screen below) without cluttering
// the main list as if it were a second customer purchase. meta_query works
// against both classic (postmeta) and HPOS order storage - confirmed
// directly against WooCommerce core's OrdersTableQuery, which supports the
// same meta_query shape as classic WP_Query.
add_filter('woocommerce_order_list_table_prepare_items_query_args', function ($args) {
    $args['meta_query'] = $args['meta_query'] ?? [];
    $args['meta_query'][] = ['key' => '_autosync_deposit_payment', 'compare' => 'NOT EXISTS'];
    return $args;
});

// ── Payment summary + link on the PARENT order's own edit screen, so staff
// have one place to see full total / deposit / balance and reach the
// (otherwise hidden-from-the-list) deposit child for refunds or Stripe
// transaction detail.
add_action('woocommerce_admin_order_data_after_order_details', function ($order) {
    $childId = (int) $order->get_meta('_autosync_deposit_order_id');
    if (!$childId) return; // not a deposit order
    $child = wc_get_order($childId);
    $fullTotal = (float) $order->get_meta('_autosync_full_total');
    $depositAmount = (float) $order->get_meta('_autosync_deposit_amount');
    $balance = (float) $order->get_meta('_autosync_balance_due');
    ?>
    <div class="order_data_column" style="clear:both; width:100%; margin-top:10px; padding-top:10px; border-top:1px solid #eee;">
        <h3>Deposit Payment Summary</h3>
        <p>
            Full Order Total: <strong><?php echo wp_kses_post(wc_price($fullTotal)); ?></strong><br>
            Deposit Required (<?php echo esc_html($order->get_meta('_autosync_deposit_pct') ?: ASWB_DEPOSIT_PCT); ?>%): <?php echo wp_kses_post(wc_price($depositAmount)); ?><br>
            Deposit Paid: <?php echo wp_kses_post(wc_price($depositAmount)); ?><br>
            Remaining Balance: <strong><?php echo wp_kses_post(wc_price($balance)); ?></strong> - collect separately, not charged automatically.
        </p>
        <?php if ($child): ?>
            <p>
                Deposit payment: <a href="<?php echo esc_url($child->get_edit_order_url()); ?>">Order #<?php echo esc_html($child->get_order_number()); ?></a>
                (<?php echo esc_html(wc_get_order_status_name($child->get_status())); ?>, <?php echo wp_kses_post(wc_price((float) $child->get_total())); ?>)
                - refunds for the actual Stripe charge happen there.
            </p>
        <?php endif; ?>
    </div>
    <?php
});

// ── Record mode + install location ON THE ORDER ────────────────────────
// Hook name confirmed against WooCommerce's own StoreApi/Routes/V1/Checkout.php:
// it fires inside create_or_update_draft_order(), before payment, with the
// order as its only argument. The session is the wrong place to read this back
// from later - a 3DS return or a webhook arrives without one.
add_action('woocommerce_store_api_checkout_update_order_meta', 'aswb_record_mode_on_order', 10, 1);
function aswb_record_mode_on_order($order) {
    if (!($order instanceof WC_Order)) return;
    $mode = aswb_effective_mode();
    $order->update_meta_data('_autosync_mode', $mode);
    if ($mode === 'install') {
        $id = WC()->session ? (string) WC()->session->get('autosync_location_id', '') : '';
        $loc = aswb_resolve_location($id);
        if ($loc) $order->update_meta_data('_autosync_install_location', $loc);
    }
    // Which state decided the rate, and what it came to. Recomputed here rather
    // than read back off the fee line, so the order carries the ANSWER and not
    // just the money - "check it in WooCommerce, not just the summary" needs
    // something to check. The amount still comes from the fee WooCommerce
    // actually charged, so the two can never disagree.
    $order->update_meta_data('_autosync_tax_state', aswb_taxable_state($mode));
    $tax = 0.0;
    foreach ($order->get_fees() as $fee) {
        if ($fee->get_name() === 'Sales Tax') $tax += (float) $fee->get_total();
    }
    $order->update_meta_data('_autosync_sales_tax', round($tax, 2));
    $order->save();
}

// ── An install order has no shipping address to show ──────────────
// Nothing ships, so printing the customer's home address under a "Shipping
// address" heading is simply untrue. Both emails/email-addresses.php and its
// plain twin gate that column on
//   ! wc_ship_to_billing_address_only() && $order->needs_shipping_address() && $shipping
// and WC_Order::needs_shipping_address() ends in this filter, which is handed
// the order - so it can be answered per order rather than per store.
//
// Install orders answer true today only because we deliberately keep a shipping
// rate alive for them (relabelled "Install at {business}" in
// aswb_price_shipping_rates): checkout/index.php throws the moment
// wooGetShippingRates() comes back empty, so the rate cannot just be removed.
//
// What this moves, checked rather than assumed: the two email address templates
// and templates/order/order-details-customer.php (My Account -> View order).
// What it does NOT move: the admin order screen, which keys its shipping column
// off $hide_core_shipping_details instead - staff keep the address. Nothing is
// erased from the order record either; only the customer-facing display changes.
//
// Hiding rather than relabelling because the heading is a bare
// esc_html_e('Shipping address', 'woocommerce') with no filter of its own, so
// renaming it would take a gettext hook or a template override. Nothing is lost:
// the Billing address column still carries the same address, under a heading
// that is actually true.
add_filter('woocommerce_order_needs_shipping_address', 'aswb_hide_install_shipping_address', 10, 3);
function aswb_hide_install_shipping_address($needs, $hide, $order) {
    return aswb_order_is_install($order) ? false : $needs;
}


// ── The totals block: what was actually collected, and where it is going ──
// Filter signature confirmed against WC_Abstract_Order::get_order_item_totals().
// This one filter reaches the customer email, the admin email, the order-received
// page and My Account together, so the figure can never say one thing in an
// email and another on a page.
add_filter('woocommerce_get_order_item_totals', 'aswb_order_item_totals', 10, 2);
function aswb_order_item_totals($rows, $order) {
    if (!is_array($rows) || !($order instanceof WC_Order)) return $rows;

    if (aswb_order_is_install($order) && isset($rows['shipping'])) {
        $business = aswb_business_name();
        $rows['shipping']['label'] = 'Installation:';
        $rows['shipping']['value'] = $business !== '' ? 'Install at ' . $business : 'Install in store';
        // 'meta' carries the shipping METHOD name, and the email template
        // rewrites a row to "Free!" when value and meta are equal on a free
        // method - which would throw this label away. Dropping meta here is
        // what keeps the line readable; checked against the template, not
        // assumed.
        unset($rows['shipping']['meta']);
    }

    $deposit = (float) $order->get_meta('_autosync_deposit_amount');
    if ($deposit <= 0) return $rows;
    $balance = (float) $order->get_meta('_autosync_balance_due');

    // A deposit order's "Total" is the full value of the goods, which is right -
    // but on its own it reads as the amount charged. These two rows say what was
    // taken and what is left, and the second one changes wording once staff mark
    // the order complete, so the "Completed order" email WooCommerce sends after
    // installation does not still ask for money already collected.
    $add = [];
    $add['aswb_deposit'] = [
        'type' => 'aswb_deposit',
        'label' => 'Deposit paid:',
        'value' => wc_price($deposit, ['currency' => $order->get_currency()]),
    ];
    if ($balance > 0) {
        $settled = $order->has_status(['completed', 'refunded']);
        $add['aswb_balance'] = [
            'type' => 'aswb_balance',
            'label' => ($settled ? 'Balance paid at install' : 'Balance due at install')
                       . (((float) $order->get_meta('_autosync_sales_tax')) > 0 ? ' (tax included):' : ':'),
            'value' => wc_price($balance, ['currency' => $order->get_currency()]),
        ];
    }

    // Insert immediately after the total, preserving every other row's order.
    $out = [];
    foreach ($rows as $k => $v) {
        $out[$k] = $v;
        if ($k === 'order_total') $out += $add;
    }
    if (!isset($out['aswb_deposit'])) $out += $add; // no order_total row - append
    return $out;
}

// ── The deposit summary, above the item table in every order email ──────
// Hooked where both the HTML and the PLAIN-TEXT order-details templates fire it
// (checked in both), so this renders in either - the admin's "New order" mail
// and the customer's deposit mail alike, each told apart by $sent_to_admin.
add_action('woocommerce_email_before_order_table', 'aswb_email_deposit_block', 10, 4);
function aswb_email_deposit_block($order, $sent_to_admin, $plain_text, $email) {
    if (!($order instanceof WC_Order)) return;
    $deposit = (float) $order->get_meta('_autosync_deposit_amount');
    if ($deposit <= 0) return;
    $full = (float) $order->get_meta('_autosync_full_total');
    $balance = (float) $order->get_meta('_autosync_balance_due');
    $settled = $order->has_status(['completed', 'refunded']);
    $cur = ['currency' => $order->get_currency()];

    // Kept as wc_price()'s own HTML. Stripping the tags here would leave the
    // currency symbol as the raw entity wc_price() emits ("&#36;"), which
    // esc_html() then turns into visible "&amp;#36;" - so each branch below
    // renders it the way that branch actually needs.
    // The deposit is a percentage of the FULL order total, and that total
    // already includes the sales tax fee - aswb_prepare_deposit_child() takes
    // it straight off $parent->get_total(). So the tax is inside both figures
    // below, and neither of them is a tax-free subtotal. Saying so here is the
    // difference between a customer reading "balance due" as the goods and
    // reading it as what they will actually hand over at the counter.
    $taxAmt = (float) $order->get_meta('_autosync_sales_tax');
    $taxState = (string) $order->get_meta('_autosync_tax_state');
    $pairs = [];
    if ($full > 0) $pairs[] = ['Order total', wc_price($full, $cur)];
    if ($taxAmt > 0) {
        $pairs[] = [($taxState !== '' ? $taxState . ' sales tax' : 'Sales tax') . ' (included above)',
                    wc_price($taxAmt, $cur)];
    }
    $pairs[] = ['Deposit paid today', wc_price($deposit, $cur)];
    if ($balance > 0) {
        $pairs[] = [($settled ? 'Balance paid at install' : 'Balance due at install')
                    . ($taxAmt > 0 ? ' (tax included)' : ''),
                    wc_price($balance, $cur)];
    }

    $locLines = aswb_location_lines(aswb_order_location($order));
    // The next step belongs to the customer, not to the shop that is taking it.
    $next = (!$sent_to_admin && !$settled) ? aswb_install_next_step() : '';

    if ($plain_text) {
        echo "\n" . ($settled ? 'DEPOSIT SUMMARY' : 'DEPOSIT PAID — BALANCE DUE AT INSTALL') . "\n";
        foreach ($pairs as $p) {
            echo $p[0] . ': ' . html_entity_decode(wp_strip_all_tags($p[1]), ENT_QUOTES, 'UTF-8') . "\n";
        }
        if ($locLines) {
            echo "\n" . 'Install location:' . "\n";
            foreach ($locLines as $l) echo $l . "\n";
        }
        if ($next !== '') echo "\n" . $next . "\n";
        echo "\n----------------------------------------\n\n";
        return;
    }

    echo '<div style="margin:0 0 24px;padding:16px 18px;border:1px solid #e4e4e4;border-radius:6px;">';
    echo '<p style="margin:0 0 10px;font-weight:600;">'
        . esc_html($settled ? 'Deposit summary' : 'Deposit paid — balance due at install')
        . '</p>';
    echo '<table cellspacing="0" cellpadding="3" border="0" style="width:100%;">';
    foreach ($pairs as $p) {
        echo '<tr><td style="text-align:left;">' . esc_html($p[0]) . '</td>'
            . '<td style="text-align:right;white-space:nowrap;">' . wp_kses_post($p[1]) . '</td></tr>';
    }
    echo '</table>';
    if ($locLines) {
        echo '<p style="margin:12px 0 0;"><strong>' . esc_html('Install location') . '</strong><br>'
            . implode('<br>', array_map('esc_html', $locLines)) . '</p>';
    }
    if ($next !== '') echo '<p style="margin:12px 0 0;">' . esc_html($next) . '</p>';
    echo '</div>';
}

// What happens next after a deposit. Filterable so a shop that does not work
// this way can say what it actually does, rather than this being a promise
// made on its behalf.
function aswb_install_next_step() {
    return (string) apply_filters(
        'aswb_install_next_step',
        "We'll call you within 24 hours to schedule your install."
    );
}

// ── The customer's deposit confirmation ──────────────────────────
// WooCommerce has no email for "took a deposit, rest due in person", and every
// stock email is bound to a status TRANSITION it will never see (see the
// trigger in aswb_sync_parent_on_deposit_paid). Registering a real WC_Email
// rather than calling wp_mail() gets this a row under WooCommerce > Settings >
// Emails, with the subject, heading and closing text editable per store, and
// the store's own email branding for free.
add_filter('woocommerce_email_classes', 'aswb_register_email_classes');
function aswb_register_email_classes($emails) {
    if (!class_exists('WC_Email')) return $emails;
    aswb_define_deposit_email();
    $emails['ASWB_Email_Customer_Deposit'] = new ASWB_Email_Customer_Deposit();
    return $emails;
}

function aswb_define_deposit_email() {
    if (class_exists('ASWB_Email_Customer_Deposit', false)) return;

    class ASWB_Email_Customer_Deposit extends WC_Email {
        public function __construct() {
            $this->id = 'aswb_customer_deposit';
            $this->customer_email = true;
            $this->title = 'Deposit received (install order)';
            $this->description = 'Sent to the customer when an install order\'s deposit is paid. '
                . 'The balance is collected in the shop, so WooCommerce sends nothing for this on its own.';
            $this->placeholders = [
                '{order_date}' => '',
                '{order_number}' => '',
                '{business}' => '',
            ];
            parent::__construct();
        }

        public function get_default_subject() {
            return 'Your install at {business} is reserved - order #{order_number}';
        }

        public function get_default_heading() {
            return 'Your install is reserved';
        }

        public function get_default_additional_content() {
            return 'Questions before your install? Just reply to this email.';
        }

        public function trigger($order_id, $order = false) {
            $this->setup_locale();
            if ($order_id && !is_a($order, 'WC_Order')) $order = wc_get_order($order_id);
            if (is_a($order, 'WC_Order')) {
                // Same guard core keeps on its own New Order mail: a 3DS return
                // and a webhook can both reach the trigger for one payment.
                if ($order->get_meta('_aswb_deposit_email_sent') === 'yes') {
                    $this->restore_locale();
                    return;
                }
                $this->object = $order;
                $this->recipient = $order->get_billing_email();
                $this->placeholders['{order_date}'] = wc_format_datetime($order->get_date_created());
                $this->placeholders['{order_number}'] = $order->get_order_number();
                $business = aswb_business_name();
                $this->placeholders['{business}'] = $business !== '' ? $business : $this->get_blogname();
            }
            $sent = false;
            if ($this->is_enabled() && $this->get_recipient()) {
                $sent = $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
            }
            if ($sent && is_a($this->object, 'WC_Order')) {
                $this->object->update_meta_data('_aswb_deposit_email_sent', 'yes');
                $this->object->save();
            }
            $this->restore_locale();
        }

        public function get_content_html() { return $this->aswb_render(false); }
        public function get_content_plain() { return $this->aswb_render(true); }

        // Composed from WooCommerce's own email actions rather than a template
        // file of our own, so the store's header, footer, item table (including
        // the line names, Part Number/Brand/Size labels and thumbnails this
        // plugin already supplies) and address block all come through unchanged.
        protected function aswb_render($plain) {
            $order = $this->object;
            $first = is_a($order, 'WC_Order') ? $order->get_billing_first_name() : '';
            $intro = 'Thanks - your deposit is in and your set is reserved. '
                . 'The balance is due when we fit them.';
            ob_start();
            if ($plain) {
                echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
                echo esc_html(wp_strip_all_tags($this->get_heading()));
                echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
                if ($first !== '') echo esc_html(sprintf('Hi %s,', $first)) . "\n\n";
                echo esc_html($intro) . "\n\n";
            } else {
                do_action('woocommerce_email_header', $this->get_heading(), $this);
                if ($first !== '') echo '<p>' . esc_html(sprintf('Hi %s,', $first)) . '</p>';
                echo '<p>' . esc_html($intro) . '</p>';
            }
            do_action('woocommerce_email_order_details', $order, false, $plain, $this);
            do_action('woocommerce_email_order_meta', $order, false, $plain, $this);
            do_action('woocommerce_email_customer_details', $order, false, $plain, $this);
            $extra = $this->get_additional_content();
            if ($extra) {
                if ($plain) {
                    echo "\n----------------------------------------\n\n";
                    echo esc_html(wp_strip_all_tags(wptexturize($extra))) . "\n\n";
                } else {
                    echo wpautop(wptexturize($extra));
                }
            }
            if ($plain) {
                echo "\n" . esc_html(wp_strip_all_tags(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text'))));
            } else {
                do_action('woocommerce_email_footer', $this);
            }
            return ob_get_clean();
        }
    }
}


function aswb_maybe_send_cors_headers($route) {
    if (strpos($route, '/wc/store/') === false) return;
    $origin = get_http_origin();
    if (!$origin || $origin !== aswb_get_allowed_origin()) return;
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, X-WC-Store-API-Nonce, Cart-Token');
    header('Access-Control-Expose-Headers: Cart-Token');
}

// ── Accept AutoSync item data on add-to-cart, structurally validated only ───
// The real price is NEVER read from here - see aswb_verify_cart_prices() below,
// which looks it up fresh against the live AutoSync API every time totals are
// calculated. This filter only records which real item a generic product
// represents (type/sku/brand/name/size/vehicle), all of it display-only.
// $add_to_cart_data's real shape, confirmed directly against WooCommerce's
// current source (CartAddItem.php): {id, quantity, variation, cart_item_data: []} -
// custom data MUST be nested under ['cart_item_data'], not set at the top
// level (an earlier draft of this got that wrong - caught via a real curl
// test against the live site: item_data/extensions came back empty and the
// price never got overridden, because this filter's return value was never
// actually reaching the cart item). The request field itself is a plain
// top-level JSON key (`autosync`), not nested under an "extensions" wrapper -
// that wrapper is a different, response-side mechanism
// (woocommerce_store_api_register_endpoint_data), unrelated to this filter.
add_filter('woocommerce_store_api_add_to_cart_data', function ($add_to_cart_data, $request) {
    $data = $request['autosync'] ?? null;
    if (!$data || empty($data['type']) || empty($data['sku']) || empty($data['brand'])) {
        return $add_to_cart_data; // not an AutoSync item, or malformed - leave untouched
    }
    if (!in_array($data['type'], ['wheel', 'tire'], true)) {
        return $add_to_cart_data; // only wheel/tire are catalog-verified against AutoSync
    }
    $add_to_cart_data['cart_item_data']['autosync'] = [
        'type' => sanitize_text_field($data['type']),
        'sku' => sanitize_text_field($data['sku']),
        'brand' => sanitize_text_field($data['brand']),
        'name' => sanitize_text_field($data['name'] ?? ''),
        'size' => sanitize_text_field($data['size'] ?? ''),
        'vehicle' => sanitize_text_field($data['vehicle'] ?? ''),
        // Cosmetic only, and host-restricted - see aswb_safe_image_url.
        'image' => aswb_safe_image_url($data['image'] ?? ''),
    ];
    return $add_to_cart_data;
}, 10, 2);

// ── Verify price server-side and override the cart line - every calculation ─
// Runs on every cart/checkout view, not just once at add-to-cart time, so a
// price change (or a since-removed SKU) is always caught before payment, and
// a submitted browser price is structurally never even read, let alone trusted.
add_action('woocommerce_before_calculate_totals', 'aswb_verify_cart_prices', 20, 1);
function aswb_verify_cart_prices($cart) {
    if (is_admin() && !defined('DOING_AJAX')) return;
    static $priceCache = [];
    static $runNumber = 0;
    $runNumber++;
    foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
        $as = $cart_item['autosync'] ?? null;
        if (!$as) {
            // TEMPORARY (2026-08-14): tracking down a real incident where one line
            // item in a mixed tire+wheel cart got charged the generic product's raw
            // placeholder price instead of the verified AutoSync price - this branch
            // is the only way that can happen (metadata missing entirely at
            // calculate-totals time). Remove this log once the cause is confirmed.
            aswb_debug_log('no_autosync_metadata', [
                'run' => $runNumber,
                'cart_item_key' => $cart_item_key,
                'product_id' => $cart_item['product_id'] ?? null,
                'quantity' => $cart_item['quantity'] ?? null,
            ]);
            continue;
        }
        $cacheKey = $as['type'] . '|' . $as['brand'] . '|' . $as['sku'];
        if (!array_key_exists($cacheKey, $priceCache)) {
            $priceCache[$cacheKey] = aswb_lookup_real_price($as['type'], $as['brand'], $as['sku']);
        }
        $price = $priceCache[$cacheKey];
        aswb_debug_log($price !== null ? 'priced' : 'lookup_failed', [
            'run' => $runNumber,
            'cart_item_key' => $cart_item_key,
            'product_id' => $cart_item['product_id'] ?? null,
            'type' => $as['type'], 'brand' => $as['brand'], 'sku' => $as['sku'],
            'price_set' => $price !== null ? $price : 0,
        ]);
        // Fail closed: an unverifiable item (API down, SKU no longer real) prices
        // at $0 rather than trusting anything the browser suggested - never charge
        // for an item this plugin couldn't independently confirm.
        $cart_item['data']->set_price($price !== null ? $price : 0);
    }
}

// TEMPORARY (2026-08-14): rolling debug log for the price-verification incident
// above, capped and readable from the settings page without server access - see
// aswb_verify_cart_prices() above and the "Price Verification Debug Log" section
// on the settings page. Remove this whole function + call sites once resolved.
function aswb_debug_log($event, $data) {
    $log = get_option('aswb_price_debug_log', []);
    array_unshift($log, array_merge(['event' => $event, 'time' => current_time('mysql')], $data));
    update_option('aswb_price_debug_log', array_slice($log, 0, 60), false);
}

function aswb_lookup_real_price($type, $brand, $sku) {
    $row = aswb_lookup_part($type, $brand, $sku);
    return $row['price'];
}

// ONE request that answers both "what does this really cost" and "who supplies
// it". Memoised for the request, because the order-line hook below asks the
// same question about the same line that aswb_verify_cart_prices() already
// asked moments earlier during the same checkout - without this, every order
// would pay for the lookup twice.
//
// i-supplierId is added ONLY when the core site has supplier settings switched
// on. Off, the parameter is never sent, nothing is recorded, and the plugin
// behaves exactly as it did before - which is what makes the switch a clean
// rollback rather than a migration.
function aswb_lookup_part($type, $brand, $sku) {
    static $memo = [];
    $key = $type . '|' . $brand . '|' . $sku;
    if (isset($memo[$key])) return $memo[$key];
    $out = ['price' => null, 'supplier' => ''];
    $endpoint = $type === 'tire' ? '/tires' : '/wheels';
    $listKey = $type === 'tire' ? 'Tires' : 'Wheels'; // response is {"MoreItems":..., "Tires"/"Wheels": [...]}, not a bare array - confirmed via direct curl, not assumed
    $params = [
        'key' => aswb_get_api_key(),
        'f-pn' => $sku,
        'f-brand' => $brand,
        'i-price' => 'true',
    ];
    if (aswb_delivery_enabled()) $params['i-supplierId'] = 'true';
    $url = ASWB_AUTOSYNC_API_BASE . $endpoint . '?' . http_build_query($params);
    $response = wp_remote_get($url, ['timeout' => 8]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return $out;
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $items = is_array($body) ? ($body[$listKey] ?? []) : [];
    if (empty($items[0]['Price'])) { $memo[$key] = $out; return $out; }
    $out['price'] = (float) $items[0]['Price'];
    $out['supplier'] = isset($items[0]['SupplierId']) ? trim((string) $items[0]['SupplierId']) : '';
    $memo[$key] = $out;
    return $out;
}

// -- Who supplied a line, for the shop's own records -------------------------
// Read from the core site's fee-config.php, which is key-protected and
// server-to-server. These names are deliberately NOT in the storefront's
// client.js: that file is downloaded by every visitor, and a supplier name is
// ours, not the customer's. Nothing here is ever rendered to a customer.
function aswb_delivery_settings() {
    $s = aswb_fee_settings();
    $d = isset($s['delivery']) && is_array($s['delivery']) ? $s['delivery'] : [];
    return [
        'enabled'   => !empty($d['enabled']),
        'tiers'     => isset($d['tiers']) && is_array($d['tiers']) ? $d['tiers'] : [],
        'map'       => isset($d['map']) && is_array($d['map']) ? $d['map'] : [],
        'suppliers' => isset($d['suppliers']) && is_array($d['suppliers']) ? $d['suppliers'] : [],
    ];
}

function aswb_delivery_enabled() {
    $d = aswb_delivery_settings();
    return $d['enabled'];
}

// "US Auto Force (#47) - National". '' when there is nothing honest to say -
// settings off, no supplier returned, or a core site too old to send the block.
// An id we cannot name still records the id, because "which supplier was this"
// is the whole question the line exists to answer.
function aswb_supplier_order_label($supplierId) {
    $id = trim((string) $supplierId);
    if ($id === '') return '';
    $d = aswb_delivery_settings();
    if (!$d['enabled']) return '';
    $name = isset($d['suppliers'][$id]) ? (string) $d['suppliers'][$id] : 'Supplier unknown - check AutoSync';
    $tierKey = isset($d['map'][$id]) ? (string) $d['map'][$id] : 'national';
    $label = isset($d['tiers'][$tierKey]['label']) && trim((string) $d['tiers'][$tierKey]['label']) !== ''
        ? (string) $d['tiers'][$tierKey]['label'] : ucfirst($tierKey);
    return $name . ' (#' . $id . ') - ' . $label;
}

// Catalog image URLs travel from the browser with the cart item. An order
// email is read by the store owner as well as the customer, so an arbitrary
// URL here would be a tracking pixel aimed at their inbox. Every AutoSync
// catalog image is served from one host over https; anything else is dropped
// rather than rendered.
// Confirmed against the live API, not inferred: wheel images are served from
// wheels.autosyncstudio.com (ImgUrlBase and Img500UrlBase), while tire images
// and brand logos come from storage.googleapis.com (autosync_tires/,
// autosync_tires/_spins/, autosync-brand-logos/). 0.10.0 listed only the
// second host, which silently dropped every wheel image - the catalog this
// store actually sells.
//
// Exact host, https only. The base arrives in the API response rather than
// being built here, so a deployment served a new host can add it through the
// filter without waiting on a plugin release.
function aswb_image_hosts() {
    return (array) apply_filters('aswb_image_hosts', [
        'wheels.autosyncstudio.com',
        'storage.googleapis.com',
    ]);
}
function aswb_safe_image_url($url) {
    $url = trim((string) $url);
    if ($url === '') return '';
    $parts = wp_parse_url($url);
    if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https') return '';
    $hosts = array_map('strtolower', aswb_image_hosts());
    if (empty($parts['host']) || !in_array(strtolower($parts['host']), $hosts, true)) return '';
    return esc_url_raw($url);
}

// Every order line was named after the generic placeholder product the cart
// actually holds - one per type - so a wheels order read "Wheel" on every
// line, with the real identity sitting in meta underneath. Built from the
// same fields the cart and checkout already display.
function aswb_line_item_name($as) {
    $brand = trim((string) ($as['brand'] ?? ''));
    $name  = trim((string) ($as['name'] ?? ''));
    // The catalog name usually leads with the brand already - do not say it
    // twice ("Fuel Fuel Rebel").
    if ($brand !== '' && $name !== '' && stripos($name, $brand) !== 0) {
        $name = $brand . ' ' . $name;
    } elseif ($name === '') {
        $name = $brand;
    }
    if ($name === '') $name = trim((string) ($as['sku'] ?? ''));
    $size = trim((string) ($as['size'] ?? ''));
    if ($name !== '' && $size !== '' && stripos($name, $size) === false) {
        $name .= ' - ' . $size;
    }
    return $name;
}

// ── Show the real AutoSync item on cart/checkout and the final order ────────
add_filter('woocommerce_get_item_data', function ($item_data, $cart_item) {
    $as = $cart_item['autosync'] ?? null;
    if (!$as) return $item_data;
    if ($as['name']) $item_data[] = ['name' => 'Item', 'value' => $as['name']];
    if ($as['size']) $item_data[] = ['name' => 'Size', 'value' => $as['size']];
    $item_data[] = ['name' => 'Part Number', 'value' => $as['sku']];
    if ($as['vehicle']) $item_data[] = ['name' => 'Vehicle', 'value' => $as['vehicle']];
    return $item_data;
}, 10, 2);

// WooCommerce renders the PRODUCT's thumbnail on an order line, which here is
// the placeholder product's - the same picture on every line, or none at all.
// The real one travelled with the item.
add_filter('woocommerce_order_item_thumbnail', 'aswb_order_item_thumbnail', 10, 2);
// The email and the admin screen want very different sizes, so build the tag
// once and let each caller say how big. (0.10.2 returned the 64px email image
// to the admin screen too, where the .thumb cell is about 38px - it overflowed
// its grey box and ran across the item name.)
//
// On object-fit: WordPress's kses DOES allow it, so it survives wp_kses_post
// in both callers. It is used for the admin, which renders in a real browser.
// It is deliberately NOT used for the email, where Outlook and Gmail ignore it
// and a fixed square would squash a non-square catalog shot; there, height:auto
// cannot distort anything, and the width ATTRIBUTE still gives Outlook a size.
function aswb_item_image_tag($item, $fallback, $px, $fit) {
    if (!is_object($item) || !method_exists($item, 'get_meta')) return $fallback;
    $url = aswb_safe_image_url((string) $item->get_meta('_autosync_image'));
    if ($url === '') return $fallback;
    $px = (int) $px;
    $style = $fit
        ? 'width:' . $px . 'px;height:' . $px . 'px;object-fit:contain;vertical-align:middle;'
        : 'width:' . $px . 'px;height:auto;vertical-align:middle;';
    return '<img src="' . esc_url($url) . '" alt="" width="' . $px . '" style="' . esc_attr($style) . '" />';
}

function aswb_order_item_thumbnail($image, $item) {
    return aswb_item_image_tag($item, $image, 64, false);
}

// The admin order screen does NOT use the filter above - confirmed in
// includes/admin/meta-boxes/views/html-order-item.php, which applies
// 'woocommerce_admin_order_item_thumbnail' ($thumbnail, $item_id, $item)
// around $product->get_image() instead. Without this, the shop owner keeps
// seeing the placeholder product's blank square on every line while the
// customer's email shows the real wheel.
add_filter('woocommerce_admin_order_item_thumbnail', 'aswb_admin_order_item_thumbnail', 10, 3);
function aswb_admin_order_item_thumbnail($thumbnail, $item_id, $item) {
    return aswb_item_image_tag($item, $thumbnail, 38, true);
}

// The admin order screen does NOT hide item meta by underscore prefix. The
// underscore only hides a key from the CUSTOMER-facing views; on the admin
// side the template skips exact matches against
// OrderItemMetaUtil::get_hidden_keys(), a fixed 12-key list, so
// _autosync_image was printed on every line as a raw URL.
add_filter('woocommerce_hidden_order_itemmeta', function ($keys) {
    $keys[] = '_autosync_image';
    return $keys;
});

// ...but the supplier IS for the shop, so it stays visible there - and the
// admin view prints the RAW key, which is why it read '_autosync_supplier:'.
// html-order-item-meta.php renders $meta->display_key and supplies the colon
// itself, so labelling it here matches the email exactly.
//
// THIS CANNOT REACH A CUSTOMER, and the reason is worth keeping:
// WC_Order_Item::get_formatted_meta_data() defaults $hideprefix to '_' and
// `continue`s on an underscore key BEFORE display_key is ever built. Only the
// admin view, which passes '' to see everything, gets this far. Read out of
// WooCommerce's own source, not assumed.
add_filter('woocommerce_order_item_display_meta_key', function ($display_key, $meta, $item) {
    if (is_object($meta) && isset($meta->key) && $meta->key === '_autosync_supplier') {
        return 'Supplier';
    }
    return $display_key;
}, 10, 3);

// Order emails ship with images off by default, which would leave the line art
// above rendering nowhere a customer actually looks.
add_filter('woocommerce_email_order_items_args', function ($args) {
    $args['show_image'] = true;
    $args['image_size'] = [64, 64];
    return $args;
});

add_action('woocommerce_checkout_create_order_line_item', function ($item, $cart_item_key, $values, $order) {
    $as = $values['autosync'] ?? null;
    if (!$as) return;
    $name = aswb_line_item_name($as);
    if ($name !== '') $item->set_name($name);
    // Labels now match what the cart and checkout already show (see
    // woocommerce_get_item_data above). "AutoSync Part Number" was our
    // internal wording on a line a customer reads.
    $item->add_meta_data('Part Number', $as['sku']);
    $item->add_meta_data('Brand', $as['brand']);
    if ($as['size']) $item->add_meta_data('Size', $as['size']);
    if ($as['vehicle']) $item->add_meta_data('Vehicle', $as['vehicle']);
    // Underscore-prefixed so WooCommerce keeps it out of the customer's view:
    // it is read back by the thumbnail filter, not something to read.
    $image = aswb_safe_image_url($as['image'] ?? '');
    if ($image !== '') $item->add_meta_data('_autosync_image', $image);
    // Who supplied this line, for the shop only. Underscore is what hides it
    // from the CUSTOMER; the admin order screen shows underscore keys unless
    // they are named in woocommerce_hidden_order_itemmeta, and this one is
    // deliberately NOT named there - the shop owner is exactly who needs it.
    //
    // THE ENABLED CHECK IS HERE, BEFORE THE LOOKUP, AND THE POSITION IS THE
    // POINT. aswb_supplier_order_label() also returns '' when the feature is
    // off - but by then aswb_lookup_part() has already run, and on any request
    // where its memo misses (an admin-created order, or a line that
    // aswb_verify_cart_prices() never asked about) that is a live API call per
    // line added to order creation on a site with this feature switched OFF.
    // A feature that is off has to cost an existing client site nothing.
    if (aswb_delivery_enabled()) {
        $supplier = aswb_supplier_order_label(aswb_lookup_part($as['type'], $as['brand'], $as['sku'])['supplier']);
        if ($supplier !== '') $item->add_meta_data('_autosync_supplier', $supplier);
    }
}, 10, 4);

// The store's own new-order email, and ONLY that one.
//
// The underscore above buys the customer-facing half for free, and takes the
// shop's email with it: WooCommerce's email item table renders VISIBLE meta
// only, so the supplier would reach the admin order screen and never the one
// place the shop owner actually reads. Hence a second, explicit rendering,
// keyed on the email id - new_order is the store's notification; customer
// emails (customer_processing_order, customer_completed_order, the invoice)
// must never show it.
//
// woocommerce_order_item_meta_end does not say which email it is rendering
// into, so the id is captured from the email header hook that runs immediately
// before it and cleared immediately after. Cleared rather than left set because
// WooCommerce sends several emails in one request and a stale id would leak
// this onto the customer's copy.
add_action('woocommerce_email_before_order_table', function ($order, $sent_to_admin, $plain_text, $email) {
    $GLOBALS['aswb_email_id'] = ($email && isset($email->id)) ? (string) $email->id : '';
}, 1, 4);
add_action('woocommerce_email_after_order_table', function () {
    $GLOBALS['aswb_email_id'] = '';
}, 99);
add_action('woocommerce_order_item_meta_end', function ($item_id, $item, $order, $plain_text) {
    if (!isset($GLOBALS['aswb_email_id']) || $GLOBALS['aswb_email_id'] !== 'new_order') return;
    if (!is_object($item) || !method_exists($item, 'get_meta')) return;
    $supplier = (string) $item->get_meta('_autosync_supplier');
    if ($supplier === '') return;
    if ($plain_text) {
        echo "\n" . 'Supplier: ' . $supplier;
    } else {
        echo '<br><small style="color:#777;">Supplier: ' . esc_html($supplier) . '</small>';
    }
}, 10, 4);
