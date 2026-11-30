<?php

/**
 * Plugin Name: Faaaster Manager
 * Plugin URI: https://faaaster.io
 * Description: This plugin is ideal to effortlessly manage your website.
 * Version: 0.16.6
 * Author: Faaaster
 * Author URI: https://faaaster.io
 * License: GPLv2 or later
 */
if (!file_exists('/app/.include/manager.php')) {
    exit;
}
require_once('/app/.include/manager.php');

global $active_plugins;
global $cfcache_enabled;
global $private;
global $current_stylesheet;

$app_id = defined('APP_ID') ? APP_ID : false;
$branch = defined('BRANCH') ? BRANCH : false;
$wp_api_key = defined('WP_API_KEY') ? WP_API_KEY : false;
// Lu à chaud (env php-fpm), constante de démarrage en repli : cf. FaaasterCloudflare::hotEnabled().
require_once(__DIR__ . '/class/cloudflare-manager.php');
$cfcache_enabled = FaaasterCloudflare::hotEnabled();
$private = defined('PRIVATE_MODE') ? PRIVATE_MODE : "false";
$app_env = ['APP_ID' => $app_id, 'BRANCH' => $branch, 'WP_API_KEY' => $wp_api_key, 'CFCACHE_ENABLED' => $cfcache_enabled];

$faaaster_api_base = defined('CUSTOM_FAAASTER_API_BASE') ? CUSTOM_FAAASTER_API_BASE : 'https://app.faaaster.io';
define('FAAASTER_API_BASE', $faaaster_api_base);

// Version du plugin, DÉRIVÉE de l'en-tête (zéro drift avec « Version: » ci-dessus).
// Exposée en HTTP via hostmanager/v1/manager_version → le dashboard détecte les
// capacités du plugin RÉELLEMENT en place (ex: SSO JWT) sans se fier à une
// métadonnée de registre périmée. cf. class/mcp-abilities.php.
if (!defined('FAAASTER_MANAGER_VERSION')) {
    $faaaster_plugin_meta = function_exists('get_file_data')
        ? get_file_data(__FILE__, array('Version' => 'Version'))
        : array('Version' => '0');
    define('FAAASTER_MANAGER_VERSION', $faaaster_plugin_meta['Version'] ?: '0');
}


// Initialize error handling as early as possible
require_once(__DIR__ . '/class/error-handler.php');

if (defined('APP_ID') && defined('BRANCH') && defined('WP_API_KEY')) {
    $errorHandler = new FaaasterErrorHandler(APP_ID, BRANCH, WP_API_KEY);
    $errorHandler->init();
}


if (strpos($_SERVER['REQUEST_URI'], 'hostmanager') !== false) {
    require_once ABSPATH . 'wp-load.php';

    $faaaster_site_state = strpos($_SERVER['REQUEST_URI'], 'site_state') !== false;

    // Store real values before filtering (only needed for site_state endpoint)
    if ($faaaster_site_state) {
        $active_plugins = (array) get_option('active_plugins', []);
        $current_stylesheet = get_option('stylesheet');
    }

    // site_state lists the updates the way the WordPress admin does: with
    // the plugins and the theme loaded, so that a publisher's updater (ACF
    // PRO, Elementor Pro, a premium theme…) adds its own. Without them, the
    // Faaaster dashboard never showed a premium update (30/11/2026). `safe=1`
    // keeps the read without them, for a site a plugin breaks.
    if (!$faaaster_site_state || !empty($_GET['safe'])) {
        // Skip all plugins for hostmanager requests to prevent fatal errors
        add_filter('option_active_plugins', 'skipplugins_plugins_filter');
        function skipplugins_plugins_filter($plugins)
        {
            return [];
        }

        // Skip theme loading to prevent theme-related fatal errors
        // Theme info is still available via filesystem scanning (wp_get_themes)
        // and active theme is determined from $current_stylesheet global
        add_filter('stylesheet', '__return_empty_string');
        add_filter('template', '__return_empty_string');
    }
}

function faaaster_disable_filters_for_manager_plugin($response)
{
    $request_url = $_SERVER['REQUEST_URI'];
    // Check if the URL contains "manager-plugin"
    if (strpos($request_url, 'hostmanager') !== false or strpos($request_url, 'sso') !== false or strpos($request_url, 'faaaster-mcp') !== false) {
        // Remove all filters on the "rest_not_logged_in" hook
        remove_all_filters('rest_not_logged_in');
        remove_all_filters('rest_authentication_errors');
    }

    return $response;
}
add_action('rest_api_init', 'faaaster_disable_filters_for_manager_plugin');

require_once(__DIR__ . '/class/plugin-manager.php');
require_once(__DIR__ . '/class/theme-manager.php');
require_once(__DIR__ . '/class/core-manager.php');
require_once(__DIR__ . '/class/site-state.php');
require_once(__DIR__ . '/class/loginSSO.php');
require_once(__DIR__ . '/class/cloudflare-manager.php');
require_once(__DIR__ . '/class/managed-cron-manager.php');
require_once(__DIR__ . '/class/auth-cookie.php');
require_once(__DIR__ . '/class/static-manager.php');
require_once(__DIR__ . '/class/event-manager.php');
require_once(__DIR__ . '/class/hostmanager-auth.php');
require_once(__DIR__ . '/class/mcp-abilities.php');
require_once(__DIR__ . '/class/wp-rocket-policy.php');
require_once(__DIR__ . '/class/loopback-tls.php');
require_once(__DIR__ . '/class/cache/bootstrap.php');
require_once(__DIR__ . '/class/image-optimization/bootstrap.php');

// Politique plateforme WP Rocket (cache de pages coupé, préchargement/RUCSS
// bridés) : hors de l'interrupteur du module cache, comme l'ancien mu-plugin
// faaaster-wp-rocket.php qu'elle remplace.
FaaasterWpRocketPolicy::register();

// Appels HTTPS du site vers lui-même (domaines servis → 127.0.0.1 dans le pod) :
// wp_remote_*() reconnaît le certificat de boucle locale. cf. class/loopback-tls.php.
FaaasterLoopbackTls::register();


$siteState = new SiteState();
$cloudflare = new FaaasterCloudflare($app_id, $branch, $wp_api_key, $cfcache_enabled, $faaaster_api_base);
$staticManager = new FaaasterStaticManager();
$pluginUpgrader = new PluginUpgrade();
$themeUpgrader = new ThemeUpgrade();
$coreUpgrader = new CoreUpgrade();
$eventManager = new FaaasterEventManager($app_id, $branch, $wp_api_key, $faaaster_api_base);

$managedCronManager = new FaaasterManagedCronManager();
$authCookieManager = new FaaasterAuthCookieManager();

// Module cache de pages (purge FastCGI + Cloudflare). Kill switch :
// FAAASTER_CACHE_MODULE_DISABLED. Démarré au chargement du fichier : le fork
// faaaster-cache-manager, s'il est là, est déjà chargé (ordre alphabétique).
faaaster_cache_boot(array(
    'cloudflare' => $cloudflare,
    'cf_enabled' => $cloudflare->isEnabled(),
    'hostmanager' => faaaster_is_hostmanager_request(),
));

// Off by default. Public OD/IP hooks must never run on isolated hostmanager requests.
faaaster_image_optimization_boot();

// Câblage Cloudflare historique (actions du fork) : seulement si le module ne
// pilote pas les purges, sinon chaque purge partirait deux fois vers Cloudflare.
if (!faaaster_cache() || FaaasterCache::fork_present()) {
    $cloudflare->init();
}
$eventManager->init();
$managedCronManager->init();
$authCookieManager->init();


function faaaster_get_check()
{
    $data = array(
        "code" => "ok",
    );

    return new WP_REST_Response($data, 200);
}

function faaaster_manager_do_remote_get(string $url, array $args = array())
{
    $headers = array(
        "X-Purge-Cache:true",
        "Host:" . wp_parse_url(home_url())['host'],
    );

    $ch = curl_init();

    //this will set the minimum time to wait before proceed to the next line to 100 milliseconds
    curl_setopt($ch, CURLOPT_URL, "$url");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIESESSION, true);
    curl_setopt($ch, CURLOPT_COOKIE, '"trial_bypass":"true"');
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 100);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    curl_exec($ch);

    //this line will be executed after 100 milliseconds

    // curl_close() ne fait plus rien depuis PHP 8.0 et est déprécié en 8.5
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
}

/**
 * HARD FLUSH — « tout vider » DÉLIBÉRÉ. Appelé UNIQUEMENT par l'endpoint REST manuel
 * (faaaster_clear_cache : bouton « Vider le cache » de l'UI Faaaster / déploiement).
 *
 * C'est le SEUL endroit qui vide l'object cache. Jamais l'opcache : validate_timestamps=1
 * dans les images, un reset ne rafraîchit rien et recompile tout le code à froid (voir
 * class/cache/hostmanager.php). PAS de coalescing : l'utilisateur a cliqué, il veut maintenant.
 */
function faaaster_manager_clear_all_cache()
{
    if (faaaster_cache()) {
        return faaaster_cache()->hostmanager()->hard_flush();
    }

    global $cfcache_enabled, $cloudflare;

    // 1) Pages (FastCGI) : délègue au cache-manager — SOURCE UNIQUE, forcé (immédiat).
    if (class_exists('rt_wp_nginx_helper') && method_exists(rt_wp_nginx_helper()->purge, 'purge_all')) {
        rt_wp_nginx_helper()->purge->purge_all(true);
    } else {
        faaaster_manager_do_remote_get("http://localhost/purge-all"); // fallback
    }

    // 2) Object cache (APCu/Redis) — vidé délibérément ici.
    wp_cache_flush();

    // 3) Pagespeed + Cloudflare
    touch('/tmp/pagespeed/cache.flush');
    if ($cloudflare && defined('APP_ID') && APP_ID && defined('WP_API_KEY') && WP_API_KEY && defined('BRANCH') && BRANCH && $cfcache_enabled == "true") {
        $cloudflare->purgeAll();
    }
    return null;
}

// Get site info
function faaaster_get_site_state($request = null)
{
    global $active_plugins;
    global $siteState;
    // fresh=1: the platform wants WordPress.org and the publishers asked now
    $fresh = $request instanceof WP_REST_Request && !empty($request->get_param('fresh'));
    $data = array(
        "code" => "ok",
        "data" => $siteState->get_site_full_state($active_plugins, $fresh)
    );

    return new WP_REST_Response($data, 200);
}




// Check integruty of core and plugins
function faaaster_integrity_check($request)
{
    exec('wp core verify-checksums --skip-plugins --skip-themes', $output, $return_var);
    if ($return_var !== 0) {
        // Handle error
        echo "Error executing command: " . implode("\n", $output);
        $core_integrity = false;
    } else {
        // Command executed successfully
        echo "Command executed successfully: " . implode("\n", $output);
        $core_integrity = true;
    }
    $plugins_integrity = shell_exec('wp plugin verify-checksums --skip-plugins --skip-themes --all --format=json');

    $data = array(
        "code" => "ok",
        "data" =>   array(
            "core" => $core_integrity,
            "plugins" => json_decode($plugins_integrity)
        )
    );

    return new WP_REST_Response($data, 200);
}

// Update core
function faaaster_update_core($request)
{
    $params = $request->get_query_params();
    $coreUpgrader = new CoreUpgrade();
    return $params ? $coreUpgrader->core_update($params) : $coreUpgrader->core_update();
}





// Clear Cache
function faaaster_clear_cache($request)
{
    // Module actif : réponse honnête (502 purge_failed si FastCGI n'a pas été vidé).
    if (faaaster_cache()) {
        return faaaster_cache()->hostmanager()->rest_clear_cache($request);
    }

    $clear_cache = faaaster_manager_clear_all_cache();

    $data = array(
        "code" => "ok",
    );

    return new WP_REST_Response($data, 200);
}

// Disable or enable emails
function faaaster_handle_email_control($request)
{
    $enable = $request->get_param('enable');

    if ($enable === 'yes') {
        update_option('disable_emails', 'no');
        return new WP_REST_Response('Emails enabled', 200);
    } else {
        update_option('disable_emails', 'yes');
        return new WP_REST_Response('Emails disabled', 200);
    }
}

// Intercept emails
function faaaster_intercept_emails($args)
{
    global $private;
    if (get_option('disable_emails') === 'yes' && $private == "true") {
        return []; // Returning an empty array to cancel email sending
    }
    return $args;
}
add_filter('wp_mail', 'faaaster_intercept_emails');


// Get DB prefix
function faaaster_get_db_prefix()
{
    global $wpdb;
    $data = array(
        "code" => "ok",
        "data" => $wpdb->base_prefix
    );

    return new WP_REST_Response($data, 200);
}

// Login
function faaaster_login()
{
    include(__DIR__ . '/request/index.php');
}

/**
 * at_rest_init
 */
function faaaster_at_rest_init()
{
    global $pluginUpgrader, $themeUpgrader, $coreUpgrader, $staticManager;

    // route url: domain.com/wp-json/$namespace/$route
    // Garde des routes hostmanager/v1 (class/hostmanager-auth.php) : Bearer
    // WP_API_KEY BLOQUANT (faaaster_hostmanager_guard) — seuls Next via le pont du
    // consumer et fstr-worker les appellent ; clear_cache, à appelants multiples,
    // passe par phases (faaaster_hostmanager_guard_phased).
    $namespace = 'hostmanager/v1';


    register_rest_route($namespace, '/site_state', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_get_site_state',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('site_state'),
    ));


    register_rest_route($namespace, '/get_check', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_get_check',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('get_check'),
    ));

    register_rest_route($namespace, '/db_prefix', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_get_db_prefix',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('db_prefix'),
    ));

    register_rest_route($namespace, '/plugin_upgrade', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$pluginUpgrader, 'plugin_upgrade'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('plugin_upgrade'),
    ));

    register_rest_route($namespace, '/plugin_install', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$pluginUpgrader, 'restInstall'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('plugin_install'),
    ));

    register_rest_route($namespace, '/plugin_toggle', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$pluginUpgrader, 'restToggle'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('plugin_toggle'),
    ));

    register_rest_route($namespace, '/theme_upgrade', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$themeUpgrader, 'theme_upgrade'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('theme_upgrade'),
    ));

    register_rest_route($namespace, '/theme_install', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$themeUpgrader, 'restInstall'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('theme_install'),
    ));

    register_rest_route($namespace, '/theme_toggle', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$themeUpgrader, 'restToggle'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('theme_toggle'),
    ));

    register_rest_route($namespace, '/plugin_list', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => [$pluginUpgrader, 'plugin_list'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('plugin_list'),
    ));

    register_rest_route($namespace, '/update_core', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'faaaster_update_core',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('update_core'),
    ));

    register_rest_route($namespace, '/reinstall_core', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$coreUpgrader, 'reinstall_core'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('reinstall_core'),
    ));

    register_rest_route($namespace, '/reinstall_plugins', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$pluginUpgrader, 'reinstall_plugins'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('reinstall_plugins'),
    ));

    register_rest_route($namespace, '/integrity_check', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_integrity_check',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('integrity_check'),
    ));

    register_rest_route($namespace, '/clear_cache', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => 'faaaster_clear_cache',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard_phased('clear_cache'),
    ));

    // Appelée en boucle locale par le module cache quand il tourne en CLI : vide
    // l'object cache de PHP-FPM (WP-CLI a son propre segment APCu). Bearer exigé.
    register_rest_route($namespace, '/flush_object_cache', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => function ($request) {
            if (faaaster_cache()) {
                return faaaster_cache()->hostmanager()->rest_flush_object_cache($request);
            }
            wp_cache_flush();
            return new WP_REST_Response(array('code' => 'ok'), 200);
        },
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('flush_object_cache'),
    ));

    register_rest_route($namespace, '/toggle_email', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'faaaster_handle_email_control',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('toggle_email'),
    ));

    register_rest_route($namespace, '/static_enable', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$staticManager, 'enableStatic'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('static_enable'),
    ));

    register_rest_route($namespace, '/static_push', array(
        'methods'   => WP_REST_Server::CREATABLE,
        'callback'  => [$staticManager, 'runStaticExport'],
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('static_push'),
    ));

    // Route publique à contrôle interne : sso/v1/login valide son jeton auprès
    // de Next (LoginSSO::fetchUserinfo) ; dernière étape du SSO « Accéder à l'admin ».
    register_rest_route('sso/v1', '/login', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_login',
        'args' => array(),
        'permission_callback' => '__return_true',
    ));

    register_rest_route($namespace, '/resources', array(
        'methods'   => WP_REST_Server::READABLE,
        'callback'  => 'faaaster_get_resources',
        'args' => array(),
        'permission_callback' => faaaster_hostmanager_guard('resources'),
    ));
}

add_action('rest_api_init', 'faaaster_at_rest_init');

/**
 * GET /wp-json/hostmanager/v1/resources
 * Returns system resource usage vs limits (OPcache, APCu, FPM, Pod memory, disk, etc.)
 * Requires: Authorization: Bearer <WP_API_KEY>
 */
function faaaster_get_resources($request)
{
    $expected_key = defined('WP_API_KEY') ? WP_API_KEY : false;
    if (!$expected_key) {
        return new WP_REST_Response(['code' => 'config_error', 'message' => 'WP_API_KEY not configured'], 500);
    }

    $auth_header = $request->get_header('Authorization');
    $token = null;
    if ($auth_header && preg_match('/^Bearer\s+(.+)$/i', $auth_header, $m)) {
        $token = trim($m[1]);
    }

    if (!$token || !hash_equals($expected_key, $token)) {
        return new WP_REST_Response(['code' => 'unauthorized', 'message' => 'Invalid or missing Bearer token'], 403);
    }

    try {
        // The wp-builder images ship the lib at /php/_tc/lib (Dockerfile: COPY php /php),
        // at the container root — never inside the client webroot /app/www.
        $metrics_lib = '/php/_tc/lib/resource-metrics.php';
        if (!file_exists($metrics_lib)) {
            return new WP_REST_Response(['code' => 'not_available', 'message' => 'Resource metrics library not found'], 500);
        }

        require_once $metrics_lib;

        $data = get_resource_metrics();

        return new WP_REST_Response(['code' => 'ok', 'data' => $data], 200);
    } catch (\Throwable $e) {
        return new WP_REST_Response([
            'code'    => 'error',
            'message' => 'Resource metrics collection failed',
        ], 500);
    }
}

// Hide WordPress errors
if (defined('HIDE_WP_ERRORS') == false) {
    define('HIDE_WP_ERRORS', true);
}

// Disable WordPress login errors
function faaaster_no_wordpress_errors()
{
    return 'Something is wrong!';
}
if (HIDE_WP_ERRORS != false) {
    add_filter('login_errors', 'faaaster_no_wordpress_errors');
}

// Hide WordPress version
function faaaster_remove_wordpress_version()
{
    return '';
}
add_filter('the_generator', 'faaaster_remove_wordpress_version');

// Add custom header for logged in admins
add_action('send_headers', function () {
    if (is_user_logged_in() && current_user_can('manage_options')) {
        header('X-WP-Admin: true');
    }
});

// Add custom header to WordPress cron requests
function faaaster_add_cron_headers($args, $url)
{
    // Check if this is a cron request to wp-cron.php
    if (strpos($url, 'wp-cron.php') !== false) {
        if (!isset($args['headers'])) {
            $args['headers'] = array();
        }
        $args['headers']['x_wp_admin'] = 'true';
    }
    return $args;
}
add_filter('http_request_args', 'faaaster_add_cron_headers', 10, 2);

// Pick out the version number from scripts and styles
function faaaster_remove_version_from_style_js($src)
{
    if (strpos($src, 'ver=' . get_bloginfo('version')))
        $src = remove_query_arg('ver', $src);
    return $src;
}
add_filter('style_loader_src', 'faaaster_remove_version_from_style_js');
add_filter('script_loader_src', 'faaaster_remove_version_from_style_js');

// WP encode emojis
function faaaster_convert_emojis_to_html($content)
{
    return wp_encode_emoji($content);
}
add_filter('content_save_pre', 'faaaster_convert_emojis_to_html');
