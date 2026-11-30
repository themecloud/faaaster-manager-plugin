<?php

// site_state tells a failed WordPress.org check from "no update": a failed
// call leaves the transient WordPress marked before calling, which holds no
// answer. Run: php test/site-state-update-checks.php

require_once __DIR__ . '/../class/site-state.php';

$failures = 0;
$check = function ($label, $actual, $expected) use (&$failures) {
    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FAIL {$label}: {$actual}, expected {$expected}\n");
    }
};

// What wp_update_plugins / wp_update_themes leave behind.
$marker = new stdClass();
$marker->last_checked = time();
$answered = new stdClass();
$answered->last_checked = time();
$answered->checked = array('twentytwentythree' => '1.6');
$answered->response = array();
$no_plugin = new stdClass();
$no_plugin->last_checked = time();
$no_plugin->checked = array();

$check('transient deleted', SiteState::update_check_state(false, 'checked'), 'failed');
$check('marker only', SiteState::update_check_state($marker, 'checked'), 'failed');
$check('answered, nothing to update', SiteState::update_check_state($answered, 'checked'), 'ok');
$check('answered, no plugin installed', SiteState::update_check_state($no_plugin, 'checked'), 'ok');

// What wp_version_check leaves behind.
$core_marker = new stdClass();
$core_marker->updates = array();
$core_marker->version_checked = '7.1.4';
$core_marker->last_checked = time();
$core_answered = clone $core_marker;
$core_answered->updates = array((object) array('response' => 'latest', 'current' => '7.1.4'));

$check('core marker only', SiteState::update_check_state($core_marker, 'updates'), 'failed');
$check('core answered', SiteState::update_check_state($core_answered, 'updates'), 'ok');

// The update caches as the WordPress admin keeps them (30/11/2026): never
// deleted on a plain read, WordPress decides when to ask again.
$calls = array();
function delete_site_transient($name) { $GLOBALS['calls'][] = "delete:$name"; return true; }
function wp_version_check() { $GLOBALS['calls'][] = 'wp_version_check'; }
function _maybe_update_core() { $GLOBALS['calls'][] = '_maybe_update_core'; }
function _maybe_update_plugins() { $GLOBALS['calls'][] = '_maybe_update_plugins'; }
function _maybe_update_themes() { $GLOBALS['calls'][] = '_maybe_update_themes'; }
function wp_update_plugins() { $GLOBALS['calls'][] = 'wp_update_plugins'; }
function wp_update_themes() { $GLOBALS['calls'][] = 'wp_update_themes'; }

SiteState::refresh_update_caches(false);
$check('a read keeps the caches, as an admin page does', implode(',', $calls), '_maybe_update_core,_maybe_update_plugins,_maybe_update_themes');
$calls = array();
SiteState::refresh_update_caches(true);
$check('fresh asks again now', implode(',', $calls), 'delete:update_core,delete:update_plugins,delete:update_themes,wp_version_check,wp_update_plugins,wp_update_themes');

// a publisher's update, whatever its shape
$check('plugin offer (object)', SiteState::offered_version((object) array('new_version' => '6.8.12')), '6.8.12');
$check('theme offer (array)', SiteState::offered_version(array('new_version' => '4.2.9')), '4.2.9');
$check('offer without version', SiteState::offered_version((object) array()), '');
$check('no offer', SiteState::offered_version(null), '');

// What the site lacks to install an offer, as the WordPress admin reads it:
// a PHP 7.4 site under WordPress 6.8.13 (30/11/2026).
$php_ok = function ($required) { return version_compare('7.4.33', $required, '>='); };
$wp_ok = function ($required) { return version_compare('6.8.13', $required, '>='); };
$json = function ($value) { return json_encode($value); };
$check('needs a newer PHP (WordPress.org object)', $json(SiteState::unmet_requirements((object) array('new_version' => '2.3.2', 'requires' => '6.0', 'requires_php' => '8.0'), $php_ok, $wp_ok)), '{"php":"8.0"}');
$check('needs a newer WordPress', $json(SiteState::unmet_requirements((object) array('new_version' => '11.3.1', 'requires' => '6.9', 'requires_php' => '7.4'), $php_ok, $wp_ok)), '{"wp":"6.9"}');
$check('needs both', $json(SiteState::unmet_requirements((object) array('requires' => '7.0', 'requires_php' => '8.1'), $php_ok, $wp_ok)), '{"php":"8.1","wp":"7.0"}');
$check('requirements met', $json(SiteState::unmet_requirements((object) array('requires' => '5.9', 'requires_php' => '7.4'), $php_ok, $wp_ok)), 'null');
$check('a theme offer (array)', $json(SiteState::unmet_requirements(array('new_version' => '3.3', 'requires' => '6.9', 'requires_php' => '7.2'), $php_ok, $wp_ok)), '{"wp":"6.9"}');
$check('no requirement stated (a publisher updater)', $json(SiteState::unmet_requirements((object) array('new_version' => '2.90'), $php_ok, $wp_ok)), 'null');
$check('WordPress.org « false » is no requirement', $json(SiteState::unmet_requirements((object) array('requires' => false, 'requires_php' => false), $php_ok, $wp_ok)), 'null');
$check('a requirement that is no version is ignored', $json(SiteState::unmet_requirements((object) array('requires_php' => '<script>'), $php_ok, $wp_ok)), 'null');
$check('no offer', $json(SiteState::unmet_requirements(null, $php_ok, $wp_ok)), 'null');
$product = new ProductState('worker', 'worker', 'ManageWP Worker', '', 'plugin', '4.9.38', '4.9.39', 1, 1);
$check('an offer without requirement says null', $json($product->get_wp_info()['update_requires']), 'null');
$product->update_requires = array('php' => '8.1');
$check('the requirement reaches site_state', $json($product->get_wp_info()['update_requires']), '{"php":"8.1"}');

// site_state runs with the plugins and the theme (the publishers' updaters);
// every other hostmanager route, and site_state with safe=1, without them
$main = file_get_contents(__DIR__ . '/../faaaster-manager-plugin.php');
$check('site_state keeps the plugins unless safe=1', strpos($main, "if (!\$faaaster_site_state || !empty(\$_GET['safe'])) {") !== false, true);
$check('the fresh parameter reaches site_state', strpos($main, "get_site_full_state(\$active_plugins, \$fresh)") !== false, true);

if ($failures) {
    exit(1);
}
echo "OK site_state reads the updates as the WordPress admin does\n";
