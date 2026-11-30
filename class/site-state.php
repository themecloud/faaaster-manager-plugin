<?php


include_once('product-state.php');


class SiteState
{
    private static $site_state = array();

    public function get_site_full_state($active_plugins, $fresh = false)
    {
        // Set error reporting to suppress notices and warnings
        $error_reporting = error_reporting();
        error_reporting(E_ERROR | E_PARSE);

        // Start output buffering at the highest level
        while (ob_get_level()) {
            ob_end_clean();
        }
        ob_start();

        try {
            if (! function_exists('get_plugins') || ! function_exists('get_mu_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            // Include the file that contains the function to check for updates
            require_once(ABSPATH . 'wp-admin/includes/update.php');

            self::refresh_update_caches($fresh);

            // A check that did not reach WordPress.org leaves its transient
            // without an answer, which reads below as "no update": say so, so
            // the platform keeps the offers it already knows.
            $update_checks = array(
                'core'    => self::update_check_state(get_site_transient('update_core'), 'updates'),
                'plugins' => self::update_check_state(get_site_transient('update_plugins'), 'checked'),
                'themes'  => self::update_check_state(get_site_transient('update_themes'), 'checked'),
            );

            $plugins_state      = array();
            $themes_state       = array();
            $wp_plugins         = get_plugins();
            $plugin_update_data = get_site_transient('update_plugins')->response ?? [];
            foreach ($wp_plugins as $name => $plugin) {

                $slug  = explode('/', $name);
                $update_version = array_key_exists($name, $plugin_update_data) ? self::offered_version($plugin_update_data[$name]) : '';
                $active = in_array($name, $active_plugins, true) ? "1" : "0";
                $state = new ProductState($slug[0], $slug[0], $plugin['Name'], "", 'plugin', $plugin['Version'], $update_version, 1, $active);
                if ($update_version !== '') {
                    $state->update_requires = self::unmet_requirements($plugin_update_data[$name]);
                }
                $plugins_state[] = $state->get_wp_info();
            }

            $wp_themes         = wp_get_themes();
            // Use stored stylesheet from global (read from DB before filtering) to correctly identify active theme
            global $current_stylesheet;
            $active_stylesheet = $current_stylesheet ?: get_option('stylesheet');
            $theme_update_data = get_site_transient('update_themes')->response ?? [];
            foreach ($wp_themes as $theme) {
                $stylesheet = $theme->get_stylesheet();
                $update_version = array_key_exists($stylesheet, $theme_update_data) ? self::offered_version($theme_update_data[$stylesheet]) : '';
                $active = $stylesheet === $active_stylesheet ? "1" : "0";
                $state = new ProductState($stylesheet, $stylesheet, $theme['Name'], "", 'theme', $theme->get('Version'), $update_version, 1, $active);
                if ($update_version !== '') {
                    $state->update_requires = self::unmet_requirements($theme_update_data[$stylesheet]);
                }
                // $state->set_active($slug);
                // $state->set_screenshot(self::get_theme_screenshot_url($slug));
                $themes_state[] = $state->get_wp_info();
            }

            return array(
                'site_info'     => self::get_site_info(),
                'plugins'       => $plugins_state,
                'themes'        => $themes_state,
                'update_checks' => $update_checks
            );
        } catch (\Throwable $e) {
            // Restore error reporting
            error_reporting($error_reporting);
            ob_end_clean();
            // a failure, never an empty inventory: read as « no plugin, no
            // update », it would wipe what the platform knows of the site;
            // the platform reads it another way (WP-CLI)
            throw $e;
        }
        // Restore error reporting
        error_reporting($error_reporting);
        ob_end_clean();
    }

    /**
     * The update caches as every WordPress admin page keeps them (admin_init):
     * asked again only once they are 12 h old, the core also on a new
     * version; an update refreshes them itself (upgrader_process_complete).
     * Deleted and asked again on every call, a dashboard view or a sync asked
     * WordPress.org and every publisher each time and rewrote the site's
     * caches (30/11/2026). Not wp_update_plugins(): Elementor Pro notes the
     * version it offers as the one checked, so it would ask again at every
     * call. $fresh: asked now, whatever their age.
     */
    public static function refresh_update_caches($fresh)
    {
        if ($fresh) {
            delete_site_transient('update_core');
            delete_site_transient('update_plugins');
            delete_site_transient('update_themes');
            wp_version_check();
            wp_update_plugins();
            wp_update_themes();
            return;
        }
        _maybe_update_core();
        _maybe_update_plugins();
        _maybe_update_themes();
    }

    /** the version an update offers, whatever shape its publisher gave it
     *  (WordPress.org: an object for a plugin, an array for a theme) */
    public static function offered_version($update)
    {
        if (is_object($update)) {
            return isset($update->new_version) ? (string) $update->new_version : '';
        }
        if (is_array($update)) {
            return isset($update['new_version']) ? (string) $update['new_version'] : '';
        }
        return '';
    }

    /**
     * What the site lacks to install the version an update offers, as the
     * WordPress admin reads it: {"php": "8.1"}, {"wp": "6.9"}, both, or null
     * when the update can install. WordPress lists such an update and refuses
     * it (« This update requires PHP 8.1 »); listed without it, the dashboard
     * offered four updates WordPress refuses on a PHP 7.4 site (30/11/2026).
     * An offer that states no requirement — most publishers' updaters — can
     * install, as for WordPress. The checks are WordPress' own; tests pass
     * theirs.
     */
    public static function unmet_requirements($update, $php_ok = 'is_php_version_compatible', $wp_ok = 'is_wp_version_compatible')
    {
        $unmet = array();
        $php = self::offer_requirement($update, 'requires_php');
        if ($php !== '' && is_callable($php_ok) && ! call_user_func($php_ok, $php)) {
            $unmet['php'] = $php;
        }
        $wp = self::offer_requirement($update, 'requires');
        if ($wp !== '' && is_callable($wp_ok) && ! call_user_func($wp_ok, $wp)) {
            $unmet['wp'] = $wp;
        }
        return $unmet ? $unmet : null;
    }

    /** a version an offer requires, '' when it states none or no version
     *  (WordPress.org writes false for « no requirement ») */
    private static function offer_requirement($update, $field)
    {
        $value = is_object($update) ? ($update->$field ?? '') : (is_array($update) ? ($update[$field] ?? '') : '');
        $value = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
        return preg_match('/^[0-9][0-9A-Za-z.\-]{0,31}$/', $value) ? $value : '';
    }

    /**
     * "ok" when the update transient holds WordPress.org's answer, "failed"
     * when it only holds the marker WordPress writes before calling: no
     * `checked` for plugins and themes, no offer for the core (the API always
     * answers at least the latest version).
     */
    public static function update_check_state($transient, $answer)
    {
        if (! is_object($transient) || ! isset($transient->$answer)) {
            return 'failed';
        }
        if ($answer === 'updates' && empty($transient->updates)) {
            return 'failed';
        }
        return 'ok';
    }

    private static function get_theme_screenshot_url($slug)
    {
        $theme_folder = get_theme_root();
        $theme_folder .= '/' . $slug;

        //file extensions https://codex.wordpress.org/Theme_Development#Screenshot
        $file_name = "";
        if (file_exists($theme_folder . '/screenshot.png')) {
            $file_name = 'screenshot.png';
        } else if (file_exists($theme_folder . '/screenshot.jpg')) {
            $file_name = 'screenshot.jpg';
        } else if (file_exists($theme_folder . '/screenshot.jpeg')) {
            $file_name = 'screenshot.jpeg';
        } else if (file_exists($theme_folder . '/screenshot.gif')) {
            $file_name = 'screenshot.gif';
        }

        if (!empty($file_name)) {
            $file = get_theme_root_uri();
            $file .= '/' . $slug . '/' . $file_name;

            return $file;
        } else {
            return "";
        }
    }

    public static function get_site_info($blog_id = null, $reset = false)
    {
        // Set error reporting to suppress notices and warnings
        $error_reporting = error_reporting();
        error_reporting(E_ERROR | E_PARSE);

        // Start output buffering at the highest level
        while (ob_get_level()) {
            ob_end_clean();
        }
        ob_start();

        try {
            if (self::$site_state != null && $reset === false && is_null($blog_id)) {
                return self::$site_state;
            }

            global $wp_version, $wpdb;

            if ((is_multisite() && is_null($blog_id)) || (is_multisite() && $blog_id == 'multisite')) {
                $home_url = network_admin_url(); // or site_url
                $admin_url = network_admin_url();
                $site_title = get_site_option('site_name');
            } else {
                $home_url = get_home_url($blog_id);
                $admin_url = get_admin_url($blog_id);
                $site_title = get_bloginfo('name');
            }

            $sql_version = $wpdb->get_var("SELECT VERSION() AS version");

            if (is_multisite() && $blog_id && $blog_id != 'multisite') {
                $time_zone = get_blog_option($blog_id, 'timezone_string');
            } else {
                $time_zone = get_option('timezone_string');
            }

            if (empty($time_zone)) {
                $time_zone = date_default_timezone_get();
                if (!$time_zone || empty($time_zone)) {
                    $time_zone = "America/Los_Angeles";
                }
            }

            $server_software = isset($_SERVER['SERVER_SOFTWARE']) && trim($_SERVER['SERVER_SOFTWARE']) !== '' ? $_SERVER['SERVER_SOFTWARE'] : 'unknown';
            $debug_mode = self::isDebugModeActive();
            $indexable = self::isIndexable();
            $autoload_size = self::getAutoloadSize();

            $site_info = array(
                'platform'            => 'wordpress',
                'site_url'            => $home_url,
                'admin_url'           => $admin_url,
                'name'                => $home_url,
                'site_title'          => $site_title,
                'site_screenshot_url' => $home_url,
                'platform_version'    => $wp_version,
                'platform_update'     => self::get_latest_wp_core_update_info(),
                'php_version'         => PHP_VERSION,
                'mysql_version'       => $sql_version,
                'timezone'            => $time_zone, //todo check on multisite
                'server_type'         => $server_software,
                'server_version'      => $server_software,
                'other_data'          => array(
                    'file_system'     => array(
                        'method' => self::get_fs_method(),
                        'config' => self::check_fs_configs() ? 1 : 0
                    ),
                    "is_network"      => ((is_multisite()) ? 1 : 0),
                    "blog_id"         => $blog_id,
                    "cache"           => function_exists('faaaster_cache_state') ? faaaster_cache_state() : null,
                    "image_optimization" => function_exists('faaaster_image_optimization_state') ? faaaster_image_optimization_state() : null,
                    "hostmanager_auth" => class_exists('FaaasterHostmanagerAuth') ? FaaasterHostmanagerAuth::stats() : null
                ),
                "is_network"          => ((is_multisite()) ? 1 : 0),
                "debug_mode"     => $debug_mode,
                "indexable"     => $indexable,
                "autoload_size" => $autoload_size,
                "free_disk_space" => self::get_free_disk_space(),
                "total_disk_space" => self::get_total_disk_space(),
            );

            if (is_multisite() && is_numeric($blog_id)) {
                $blog_details = get_blog_details($blog_id);
                if (!empty($blog_details)) {
                    $site_info['other_data']['multisite_data'] = array(
                        'registered'   => $blog_details->registered,
                        'last_updated' => $blog_details->last_updated,
                    );
                }
            }

            self::$site_state = $site_info;
            // Restore error reporting
            error_reporting($error_reporting);
            ob_end_clean();
            return self::$site_state;
        } catch (Exception $e) {
            // Restore error reporting
            error_reporting($error_reporting);
            ob_end_clean();
            return self::$site_state;
        }
    }

    /**
     * @return string direct|ssh2|ftpext|ftpsockets
     */
    public static function get_fs_method()
    {
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/misc.php'); // extract_from_markers() wp-super-cache deactivation fatal error fix

        return get_filesystem_method();
    }

    # Get free disk space
    public static function get_free_disk_space()
    {
        return disk_free_space("/app/www");
    }

    # Get total disk space
    public static function get_total_disk_space()
    {
        return disk_total_space("/app");
    }


    public static function check_fs_configs()
    {

        $fs_method = self::get_fs_method();

        if ($fs_method == "direct") {
            return true;
        }

        $credentials['connection_type'] = $fs_method;
        $credentials['hostname'] = (defined('FTP_HOST')) ? FTP_HOST : "";
        $credentials['username'] = (defined('FTP_USER')) ? FTP_USER : "";
        $credentials['password'] = (defined('FTP_PASS')) ? FTP_PASS : "";
        $credentials['public_key'] = (defined('FTP_PUBKEY')) ? FTP_PUBKEY : "";
        $credentials['private_key'] = (defined('FTP_PRIKEY')) ? FTP_PRIKEY : "";

        if (
            (!empty($credentials['password']) && !empty($credentials['username']) && !empty($credentials['hostname'])) ||
            ('ssh' == $credentials['connection_type'] && !empty($credentials['public_key']) && !empty($credentials['private_key']))
        ) {
            return true;
        } else {
            return false;
        }
    }

    public static function isDebugModeActive()
    {

        if (defined('WP_DEBUG') && WP_DEBUG) {
            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG || defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY) {
                return (1);
            }
        } else {
            return (0);
        }
    }
    public static function isIndexable()
    {

        if (1 === (int) get_option('blog_public')) {
            return 0;
        } else {
            return 1;
        }
    }

    private static function getAutoloadSize()
    {
        require_once ABSPATH . 'wp-load.php';
        global $wpdb;
        $prefix = $wpdb->prefix;
        $query = "SELECT SUM(LENGTH(option_value)) as alsize FROM " . $prefix . "options WHERE autoload = 'yes'";

        $autoload_size = $wpdb->get_results($query);
        return $autoload_size[0]->alsize;
    }

    private static function get_latest_wp_core_update_info()
    {
        $updates = get_site_transient('update_core');
        // Check if there are any updates available
        if (!empty($updates->updates) && is_array($updates->updates)) {
            foreach ($updates->updates as $update) {
                // Check for the latest version that is not the current version
                if ($update->response == 'upgrade' && version_compare($update->current, get_bloginfo('version'), '>')) {
                    // Return the update information
                    return $update->current;
                }
            }
        }
        return "";
    }
}
