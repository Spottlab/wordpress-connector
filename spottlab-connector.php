<?php
/**
 * Plugin Name: Spottlab connector
 * Description: Connects this site to Spottlab, so you hear as soon as it goes down, needs an update or is at risk.
 * Version: 1.6.3
 * Requires at least: 5.8
 * Requires PHP: 7.2
 * Tested up to: 7.2
 * Author: Spottlab
 * Author URI: https://spottlab.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://github.com/Spottlab/wordpress-connector
 */
if (! defined('ABSPATH')) {
    exit; // No direct access.
}

class WP_Health_Check_Plugin
{
    const VERSION = '1.6.3';

    const OPTION_TOKEN = 'health_check_api_token';

    const NAMESPACE_ = 'health/v1';

    /**
     * Where updates come from: the releases of the public repository named in
     * the Update URI header, never Spottlab. Each release says what it is in
     * update.json, signed with Spottlab's release key; only a release signed
     * with it is offered, and only a download matching what was signed is
     * installed. Whoever gets into the repository cannot sign one.
     */
    const UPDATE_URI = 'https://github.com/Spottlab/wordpress-connector';

    const UPDATE_KEY = 'p6N6HwMxnnOm1kMDhDT/uTJVQrG5bdkIrN2bVdnL2Qk=';

    const UPDATE_CACHE = 'spottlab_connector_release';

    /** What a size walk cut short had measured so far, and when it began (sizes_report). */
    const SIZES_CACHE = 'spottlab_connector_sizes';

    /** The sizes of the last walk that went all the way, and when (sizes_report). */
    const SIZES_LAST = 'spottlab_connector_sizes_last';

    /**
     * How long either is used, in seconds: sizes are asked for once a day,
     * so three of them. Past that a walk begins again from nothing, and
     * sizes older than that are not given out as the site's.
     */
    const SIZES_KEPT = 259200;

    /**
     * How each of WordPress's looks at WordPress.org for plugin and theme
     * updates went (note_update_check), and how old its list may be before
     * the full report has it look again (refresh_update_lists): two hours,
     * as often as WordPress looks itself when WP-Cron runs the check. The
     * looks share ten seconds, well inside the 30 Spottlab waits.
     */
    const UPDATE_CHECKS = 'spottlab_connector_update_checks';

    const UPDATE_LIST_MAX_AGE = 7200;

    const UPDATE_CHECK_SECONDS = 10;

    /**
     * The section of the full report a WooCommerce shop adds
     * (woocommerce_report), beside WordPress's own Site Health sections.
     */
    const SHOP_SECTION = 'spottlab-woocommerce';

    /**
     * Where the email check's test email goes (mail_check): Spottlab's own
     * address, written here and never taken from a request. Whoever holds
     * the token, Spottlab itself or someone who broke into it, can have the
     * site send this one email, with nothing of theirs in it, to this
     * address alone.
     */
    const MAIL_CHECK_TO = 'smtp-check@spottlab.com';

    /** When the last test email was sent, as a Unix time (mail_check). */
    const MAIL_CHECK_LAST = 'spottlab_connector_mail_check';

    /**
     * At most one test email in this long, in seconds, however often it is
     * asked for. Spottlab asks once a day, and hourly while sending fails;
     * a little under the hour, so that hourly retry is never refused.
     */
    const MAIL_CHECK_EVERY = 3000;

    /** How long the mail server gets to answer a test email, in seconds. */
    const MAIL_CHECK_TIMEOUT = 15;

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_filter('rest_pre_dispatch', [$this, 'never_cache'], 10, 3);
        add_filter('rest_post_dispatch', [$this, 'never_cache'], 10, 3);
        add_action('admin_menu', [$this, 'register_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('http_api_debug', [$this, 'note_update_check'], 10, 5);
        add_filter('update_plugins_github.com', [$this, 'offer_update'], 10, 3);
        add_filter('upgrader_pre_download', [$this, 'download_update'], 10, 4);
        add_filter('upgrader_source_selection', [$this, 'keep_folder'], 10, 4);
        add_filter('plugins_api', [$this, 'plugin_information'], 10, 3);
    }

    /* ---------------------- REST route ---------------------- */

    public function register_routes()
    {
        register_rest_route(self::NAMESPACE_, '/check', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_check'],
            'permission_callback' => [$this, 'authorize'],
        ]);
    }

    /**
     * Every answer on this route, refusals included, is for the one asking,
     * now. The token travels in a header, which page caches do not key on: a
     * cached answer would tell Spottlab "ok" while the site is down, and hand
     * the diagnostics to anyone who asks without a token. So no cache may keep
     * it — the headers for any cache that reads them, and LiteSpeed Cache's
     * own switch, since it caches the REST API by default and sets its own.
     * Before the answer, so the switch is set however early a cache decides;
     * after it, for the headers.
     */
    public function never_cache($response, $server, $request)
    {
        if (strpos($request->get_route(), '/'.self::NAMESPACE_.'/') !== 0) {
            return $response;
        }

        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        do_action('litespeed_control_set_nocache', 'Spottlab health check');

        if ($response instanceof WP_HTTP_Response) {
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
            $response->header('X-LiteSpeed-Cache-Control', 'no-cache');
        }

        return $response;
    }

    /**
     * Shared-secret auth via the X-Health-Token header. The token is
     * mandatory: it is generated by the Spottlab dashboard and pasted here, and
     * until that happens every request is rejected — including Spottlab's own
     * handshake, which relies on the 401 to tell "token not set up yet"
     * apart from "token accepted".
     */
    public function authorize(WP_REST_Request $request)
    {
        $configured_token = get_option(self::OPTION_TOKEN, '');

        if (empty($configured_token)) {
            return new WP_Error(
                'health_check_no_token',
                'No access token is configured. Paste the token from the Spottlab dashboard into Settings → Spottlab connector.',
                ['status' => 401]
            );
        }

        // The header alone, as Spottlab sends it: a token in the address
        // would be kept in access logs and browser history.
        $provided = $request->get_header('x-health-token');

        if (! is_string($provided) || ! hash_equals($configured_token, $provided)) {
            return new WP_Error(
                'health_check_bad_token',
                'Invalid access token.',
                ['status' => 401]
            );
        }

        return true;
    }

    public function handle_check(WP_REST_Request $request)
    {
        $start = microtime(true);

        $want_full = $this->flag_requested($request, 'full');
        $want_software = $this->flag_requested($request, 'software');
        $want_sizes = $this->flag_requested($request, 'sizes');

        // Basic liveness always runs: is the page/database actually working?
        // If the mu-plugin executed, WP core + plugins + theme loaded without a
        // fatal; a quick DB ping confirms the site can serve real requests.
        $db = $this->check_database();
        $ok = ($db['ok'] !== false);

        $payload = [
            'status' => $ok ? 'ok' : 'error',
            'connector_version' => self::VERSION,
        ];

        // Full diagnostic report — only when explicitly requested. Includes the
        // core/DB/disk/memory checks plus the full Site Health info (same data
        // as Tools -> Site Health -> Info).
        if ($want_full) {
            $checks = [
                'core' => $this->check_core(),
                'db' => $db,
                'disk' => $this->check_disk_space(),
                'memory' => $this->check_memory(),
            ];

            foreach ($checks as $check) {
                if ($check['ok'] === false) {
                    $ok = false;
                }
            }

            // Before Site Health, which lists the updates WordPress knows of.
            // Whatever the look at WordPress.org does, the checks above stand:
            // it is not one of them, so a failed look fails nothing.
            if ($db['ok'] !== false) {
                $this->refresh_update_lists();
            }

            $payload['status'] = $ok ? 'ok' : 'error';
            $payload['checks'] = $checks;
            $payload['site_health'] = $this->site_health_report();

            // A WooCommerce shop says how its orders and payments are
            // going too, as one more section. Not one of the checks: a
            // shop with no orders is not a site that is down.
            $shop = $this->woocommerce_report();
            if ($shop !== null) {
                $payload['site_health'][self::SHOP_SECTION] = $shop;
            }
            $payload['update_checks'] = $this->update_checks_report();
        }

        // What the site runs, for Spottlab to check against known
        // vulnerabilities — only when explicitly requested.
        if ($want_software) {
            $payload['software'] = $this->software_report();
        }

        // Directory and database sizes — only when explicitly requested. These
        // are the numbers ?full=1 reports as "loading...", and they cost a
        // recursive filesystem walk, so they get their own flag.
        if ($want_sizes) {
            $payload['sizes'] = $this->sizes_report();
        }

        $payload['response_ms'] = round((microtime(true) - $start) * 1000, 2);

        // A test email, only when asked for with a check code. After the
        // time is taken: what the mail server takes is not the site's.
        if ($request->has_param('mail')) {
            $payload['mail'] = $this->mail_check($request->get_param('mail'));
        }

        $response = new WP_REST_Response($payload);
        $response->set_status($ok ? 200 : 503);

        return $response;
    }

    /**
     * True if the query param is present and truthy (e.g. ?full=1,
     * ?software=true, or a bare ?full).
     */
    private function flag_requested(WP_REST_Request $request, $name)
    {
        if (! $request->has_param($name)) {
            return false;
        }

        $value = $request->get_param($name);

        // A bare flag (?full) arrives as an empty string — treat as true.
        return $value === '' || $value === null
            || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    /* ---------------------- Email check ---------------------- */

    /**
     * Sends one test email through whatever sends this site's email (an
     * SMTP plugin, or PHP's mail()), so Spottlab hears when it stops
     * going: an SMTP password or API key that expired, a mail server that
     * refuses the site. Says only whether WordPress handed it on, and why
     * not when it did not.
     *
     * Nothing of the request goes into the email but the check code, held
     * to 32 hex digits: the address is MAIL_CHECK_TO, the subject and the
     * text are this plugin's. And one at most in MAIL_CHECK_EVERY, claimed
     * in a single UPDATE, so requests landing together cannot each send.
     *
     * @return array{sent: ?bool, error?: string}
     */
    private function mail_check($code)
    {
        if (! is_string($code) || preg_match('/^[0-9a-f]{32}$/', $code) !== 1) {
            return ['sent' => null];
        }

        global $wpdb;
        $now = time();

        // The row to claim, made the first time. Not autoloaded: it is
        // read only here.
        add_option(self::MAIL_CHECK_LAST, '0', '', 'no');

        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
            (string) $now,
            self::MAIL_CHECK_LAST,
            $now - self::MAIL_CHECK_EVERY
        ));
        wp_cache_delete(self::MAIL_CHECK_LAST, 'options');

        if ($claimed !== 1) {
            return ['sent' => null];
        }

        $error = null;
        $on_failure = function ($wp_error) use (&$error) {
            $error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : 'The email could not be sent.';
        };
        // PHPMailer waits five minutes on a mail server by default; Spottlab
        // waits 30 seconds for the answer.
        $timeout = function ($phpmailer) {
            $phpmailer->Timeout = self::MAIL_CHECK_TIMEOUT;
        };

        add_action('wp_mail_failed', $on_failure);
        add_action('phpmailer_init', $timeout, PHP_INT_MAX);

        try {
            $sent = wp_mail(
                self::MAIL_CHECK_TO,
                'Spottlab email check',
                "This is the Spottlab connector on ".home_url().", checking that the site can send email. Nothing needs doing.\n\nCheck code: ".$code."\n",
                ['X-Spottlab-Check: '.$code]
            );
        } catch (Throwable $e) {
            $sent = false;
            $error = $e->getMessage();
        } finally {
            remove_action('wp_mail_failed', $on_failure);
            remove_action('phpmailer_init', $timeout, PHP_INT_MAX);
        }

        if ($sent) {
            return ['sent' => true];
        }

        $error = trim(wp_strip_all_tags((string) $error));

        return ['sent' => false, 'error' => $error !== '' ? $error : 'WordPress could not send the email, and did not say why.'];
    }

    /* ---------------------- Installed software ---------------------- */

    /**
     * What the site runs: the WordPress version, and every plugin and theme by
     * its WordPress.org slug and version, active or not. Spottlab checks these
     * against public vulnerability databases itself, so nothing is scanned
     * here and no security plugin is needed.
     */
    private function software_report()
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH.'wp-admin/includes/plugin.php';
        }

        $plugins = [];
        foreach (get_plugins() as $file => $data) {
            // "wordpress-seo/wp-seo.php" is the plugin "wordpress-seo"; a plugin
            // that is a single file ("hello.php") is named after the file.
            $slug = strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');

            $plugins[] = [
                'slug' => $slug,
                'name' => ! empty($data['Name']) ? $data['Name'] : $slug,
                'version' => isset($data['Version']) ? (string) $data['Version'] : '',
                'active' => is_plugin_active($file),
            ];
        }

        $themes = [];
        $in_use = [get_stylesheet(), get_template()];
        foreach (wp_get_themes() as $slug => $theme) {
            $themes[] = [
                'slug' => $slug,
                'name' => $theme->get('Name') ?: $slug,
                'version' => (string) $theme->get('Version'),
                // A child theme's parent is in use too.
                'active' => in_array($slug, $in_use, true),
            ];
        }

        return [
            'core' => ['version' => get_bloginfo('version')],
            'plugins' => $plugins,
            'themes' => $themes,
        ];
    }

    /* ---------------------- Directory / database sizes ---------------------- */

    /**
     * Directory and database sizes, as raw bytes.
     *
     * WordPress fills these in asynchronously in wp-admin, which is why they
     * come back as "loading..." in the ?full=1 Site Health report. We compute
     * them here instead. Deliberately NOT via WP_Debug_Data::get_sizes(): that
     * has been deprecated since 5.6, and on a site with WP_DEBUG_LOG enabled it
     * would append a deprecation notice to debug.log on every poll.
     *
     * Each entry is {bytes, status}. `bytes` is null unless status is "ok".
     *
     * Every poll measures anew. WordPress keeps the sizes it has walked in
     * its `dirsize_cache` transient for ten years, and clears a folder from
     * it only when a file is uploaded to or deleted from the media library
     * below it: read from there, plugins, themes and anything written
     * outside the media library (backups, caches, logs) kept the size of the
     * first poll for good. So recurse_dirsize() is given a cache of our own,
     * which it then uses in place of the transient.
     *
     * A site too large to walk within one request's time is walked over
     * several: what a walk cut short had measured is kept (SIZES_CACHE) for
     * the next poll to go on from, for up to SIZES_KEPT, after which the
     * walk begins again, so nothing measured then is given out for good.
     * While such a walk is still under way, the poll answers with the last
     * one that went all the way (SIZES_LAST), as long as it is no older than
     * that either: going on from a walk only until it was through, and then
     * from nothing, a site that took two requests to walk had no sizes every
     * other day.
     */
    private function sizes_report()
    {
        $upload_dir = wp_get_upload_dir();

        // No trailing slashes — recurse_dirsize compares raw path strings.
        $paths = [
            'wordpress_size' => untrailingslashit(ABSPATH),
            'themes_size' => untrailingslashit(get_theme_root()),
            'plugins_size' => untrailingslashit(WP_PLUGIN_DIR),
            'uploads_size' => untrailingslashit($upload_dir['basedir']),
        ];

        if (function_exists('wp_get_font_dir')) {
            $font_dir = wp_get_font_dir();
            if (! empty($font_dir['basedir'])) {
                $paths['fonts_size'] = untrailingslashit($font_dir['basedir']);
            }
        }

        // Each walk skips the directories measured separately that lie inside
        // it, so nothing is counted twice: the WordPress total walks ABSPATH
        // without themes, plugins and uploads, and uploads is walked without
        // the fonts folder, which has been inside it since WordPress 6.5.
        $exclude = [];

        foreach ($paths as $name => $path) {
            $exclude[$name] = [];

            foreach ($paths as $other => $inner) {
                if ($other !== $name && strpos($inner.'/', $path.'/') === 0 && $inner !== $path) {
                    $exclude[$name][] = $inner;
                }
            }
        }

        // What a walk cut short had measured, by entry. One cache an entry:
        // recurse_dirsize() looks a folder up in the cache it is given before
        // it asks whether to skip it, so a folder measured for one entry and
        // found in the cache of the walk around it was counted in both.
        // That is what the shared transient did after every media upload:
        // plugins and themes went into the WordPress size as well, and into
        // the total twice.
        $progress = get_transient(self::SIZES_CACHE);
        $resumed = is_array($progress) && isset($progress['started'], $progress['caches'])
            && is_int($progress['started']) && is_array($progress['caches'])
            && $progress['started'] >= time() - self::SIZES_KEPT;
        $started = $resumed ? $progress['started'] : time();
        $caches = $resumed ? $progress['caches'] : [];

        $budget = $this->size_time_budget();
        $report = [];
        $total = 0;
        $cut_short = false;

        foreach ($paths as $name => $path) {
            if (! is_dir($path)) {
                $report[$name] = ['bytes' => 0, 'status' => 'missing'];

                continue;
            }

            if (microtime(true) - WP_START_TIMESTAMP >= $budget) {
                $report[$name] = ['bytes' => null, 'status' => 'timeout'];
                $total = null;
                $cut_short = true;

                continue;
            }

            $cache = isset($caches[$name]) && is_array($caches[$name]) ? $caches[$name] : [];
            $size = recurse_dirsize($path, $exclude[$name], $budget, $cache);
            $caches[$name] = $cache;

            if ($size === false) {
                // Unreadable — usually a permissions problem.
                $report[$name] = ['bytes' => null, 'status' => 'unreadable'];
                $total = null;

                continue;
            }

            if ($size === null) {
                $report[$name] = ['bytes' => null, 'status' => 'timeout'];
                $total = null;
                $cut_short = true;

                continue;
            }

            $report[$name] = ['bytes' => (int) $size, 'status' => 'ok'];

            if ($total !== null) {
                $total += (int) $size;
            }
        }

        if ($cut_short) {
            set_transient(self::SIZES_CACHE, [
                'started' => $started,
                'caches' => array_map([$this, 'measured_so_far'], $caches),
            ], self::SIZES_KEPT);

            $last = get_transient(self::SIZES_LAST);

            if (is_array($last) && isset($last['at'], $last['report']) && is_int($last['at']) && is_array($last['report'])
                && $last['at'] >= time() - self::SIZES_KEPT) {
                return $last['report'];
            }
        } else {
            delete_transient(self::SIZES_CACHE);
        }

        $database = $this->database_size();

        $report['database_size'] = $database > 0
            ? ['bytes' => $database, 'status' => 'ok']
            : ['bytes' => null, 'status' => 'unavailable'];

        // A total is only meaningful once every part of it is known.
        $report['total_size'] = ($total !== null && $database > 0)
            ? ['bytes' => $total + $database, 'status' => 'ok']
            : ['bytes' => null, 'status' => 'unavailable'];

        if ($report['total_size']['status'] === 'ok') {
            // Dated from when the walk began: what it went on from was
            // measured then, not when it got through.
            set_transient(self::SIZES_LAST, ['at' => $started, 'report' => $report], self::SIZES_KEPT);
        }

        return $report;
    }

    /**
     * Of a walk's cache, what the next poll needs to go on from where this
     * one stopped: the folders measured whole whose parent was not. The
     * rest (every folder below those, and the ones the walk stopped in) is
     * left out, so a site with a hundred thousand folders does not keep a
     * row that size.
     */
    private function measured_so_far($cache)
    {
        $kept = [];

        foreach (is_array($cache) ? $cache : [] as $directory => $size) {
            $parent = dirname($directory);

            if (is_int($size) && ! (isset($cache[$parent]) && is_int($cache[$parent]))) {
                $kept[$directory] = $size;
            }
        }

        return $kept;
    }

    /**
     * How long the size walk may run for, in seconds. Mirrors WordPress's own
     * guard, but also caps it: a host with a very high time limit shouldn't let
     * one poll tie up a PHP worker for minutes.
     */
    private function size_time_budget()
    {
        $max = function_exists('ini_get') ? (int) ini_get('max_execution_time') : 0;

        // Defaults to 0 under CLI, and some hosts hide the value entirely.
        if ($max <= 0) {
            $max = 30;
        }

        if ($max > 20) {
            // Leave headroom so the response itself doesn't get killed.
            $max -= 2;
        }

        return min($max, 25);
    }

    /**
     * Total size of the database, in bytes.
     */
    private function database_size()
    {
        global $wpdb;

        $size = 0;
        $rows = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);

        if ($wpdb->num_rows > 0) {
            foreach ($rows as $row) {
                $size += $row['Data_length'] + $row['Index_length'];
            }
        }

        return (int) $size;
    }

    /* ---------------------- Individual checks ---------------------- */

    private function check_core()
    {
        // If we got this far, WP core, plugins, and theme all loaded without a fatal.
        return [
            'ok' => true,
            'message' => 'WordPress core loaded successfully.',
        ];
    }

    private function check_database()
    {
        global $wpdb;

        $result = $wpdb->get_var('SELECT 1');

        if ($result !== '1') {
            return [
                'ok' => false,
                'message' => 'Database query failed.',
                'error' => $wpdb->last_error,
            ];
        }

        return [
            'ok' => true,
            'message' => 'Database connection healthy.',
        ];
    }

    private function check_disk_space()
    {
        // A host can switch these off (disable_functions), and then calling
        // them is a fatal error, not a false.
        if (! function_exists('disk_free_space') || ! function_exists('disk_total_space')) {
            return [
                'ok' => true,
                'message' => 'Disk space info unavailable on this host.',
            ];
        }

        $path = ABSPATH;
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        if ($free === false || $total === false || ! $total) {
            return [
                'ok' => true, // don't fail the whole check if the host disallows this
                'message' => 'Disk space info unavailable on this host.',
            ];
        }

        $free_percent = round(($free / $total) * 100, 1);
        $ok = $free_percent > 5.0; // alert if less than 5% free

        return [
            'ok' => $ok,
            'free_percent' => $free_percent,
            'free_bytes' => $free,
            'message' => $ok ? 'Sufficient disk space.' : 'Low disk space.',
        ];
    }

    private function check_memory()
    {
        $limit_str = ini_get('memory_limit');
        $usage = memory_get_usage(true);
        $limit_bytes = $this->to_bytes($limit_str);

        if ($limit_bytes <= 0) {
            return [
                'ok' => true,
                'message' => 'Memory limit unbounded or unavailable.',
            ];
        }

        $usage_percent = round(($usage / $limit_bytes) * 100, 1);
        $ok = $usage_percent < 90.0;

        return [
            'ok' => $ok,
            'usage_percent' => $usage_percent,
            'limit' => $limit_str,
            'message' => $ok ? 'Memory usage normal.' : 'High memory usage.',
        ];
    }

    private function to_bytes($val)
    {
        $val = trim($val);
        if ($val === '' || $val === '-1') {
            return -1;
        }

        $unit = strtolower(substr($val, -1));
        $num = (int) $val;

        switch ($unit) {
            case 'g': return $num * 1024 * 1024 * 1024;
            case 'm': return $num * 1024 * 1024;
            case 'k': return $num * 1024;
            default:  return $num;
        }
    }

    /* ---------------------- Site Health / diagnostics ---------------------- */

    /**
     * Full site diagnostics, mirroring Tools -> Site Health -> Info, as a
     * structured object: { section: { field: value, ... }, ... }.
     *
     * Directory/database sizes come back as "loading..." — WordPress computes
     * those asynchronously in wp-admin and we don't block the request on a
     * recursive filesystem walk here.
     */
    private function site_health_report()
    {
        $out = [];
        foreach ($this->get_debug_data() as $section => $details) {
            // Skip empty or private sections, matching WordPress's copy output.
            if (empty($details['fields']) || ! empty($details['private'])) {
                continue;
            }

            $fields = [];
            foreach ($details['fields'] as $key => $field) {
                if (! empty($field['private'])) {
                    continue;
                }
                // Prefer the concise, untranslated "debug" value when present.
                $value = array_key_exists('debug', $field) ? $field['debug'] : $field['value'];
                $fields[$key] = $this->normalize_debug_value($value);
            }
            $out[$section] = $fields;
        }

        return $out;
    }

    /**
     * Load WordPress's Site Health debug data. Requires a few wp-admin includes
     * because this runs on a front-end REST request, not in the admin: each
     * one, every time, since another plugin may have loaded the class and not
     * what it calls (file.php's get_home_path() for robots.txt, say).
     */
    private function get_debug_data()
    {
        foreach (['plugin.php', 'update.php', 'misc.php', 'file.php', 'class-wp-debug-data.php'] as $inc) {
            require_once ABSPATH.'wp-admin/includes/'.$inc;
        }

        return WP_Debug_Data::debug_data();
    }

    /**
     * Coerce a Site Health field value into a clean JSON value, following the
     * same conventions as WordPress's text export (bools stay bool, nested
     * arrays stay one level deep, empty non-"0" values become "undefined").
     */
    private function normalize_debug_value($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_array($value)) {
            $nested = [];
            foreach ($value as $k => $v) {
                $nested[$k] = is_bool($v) ? $v : (string) $v;
            }

            return $nested;
        }
        if ($value === '' || $value === null) {
            return 'undefined';
        }

        return $value;
    }

    /* ---------------------- WooCommerce ---------------------- */

    /**
     * On a WooCommerce shop: whether orders and payments are coming through,
     * and whether the shop is set up to take them. Counts, times, settings
     * and the names of gateways and template files only: never an order,
     * what was in it, what it came to, or who placed it.
     *
     * Null where WooCommerce is not active. Each part is read on its own and
     * left out if WooCommerce cannot give it (an older version, an extension
     * in the way), so one that fails costs the report nothing else, and
     * Spottlab reads a figure that is missing as not known.
     */
    private function woocommerce_report()
    {
        if (! class_exists('WooCommerce') || ! function_exists('WC') || ! function_exists('wc_get_orders')) {
            return null;
        }

        $report = ['version' => defined('WC_VERSION') ? (string) WC_VERSION : 'undefined'];

        foreach (['shop_setup', 'shop_gateways', 'shop_orders', 'shop_queue', 'shop_templates', 'shop_stock', 'shop_webhooks'] as $part) {
            try {
                $report = array_merge($report, (array) $this->{$part}());
            } catch (Throwable $e) {
                // Left out.
            }
        }

        return $report;
    }

    /**
     * Whether the shop is open and whole: WooCommerce's own database update
     * waiting after a plugin update, "coming soon" mode (9.1+), and the pages
     * a shop cannot do without.
     */
    private function shop_setup()
    {
        $out = [];

        if (class_exists('WC_Install') && is_callable(['WC_Install', 'needs_db_update'])) {
            $out['database_update_needed'] = (bool) WC_Install::needs_db_update();
        }

        $soon = get_option('woocommerce_coming_soon', null);
        if (is_string($soon) && $soon !== '') {
            $out['coming_soon'] = $soon === 'yes';
        }

        if (function_exists('wc_get_page_id')) {
            $missing = [];
            foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
                $id = (int) wc_get_page_id($page);
                if ($id < 1 || get_post_status($id) !== 'publish') {
                    $missing[] = $page;
                }
            }
            $out['pages_missing'] = $missing;
        }

        return $out;
    }

    /**
     * The payment gateways switched on, by id, and those of them that say
     * they are in test or sandbox mode. Gateways keep that setting each in
     * its own way, so this asks the usual ones: a guess that can miss a
     * gateway, never one that names a live gateway as testing.
     */
    private function shop_gateways()
    {
        $gateways = WC()->payment_gateways();
        if (! is_object($gateways) || ! method_exists($gateways, 'payment_gateways')) {
            return [];
        }

        $enabled = [];
        $testing = [];

        foreach ((array) $gateways->payment_gateways() as $gateway) {
            if (! is_object($gateway) || ! isset($gateway->enabled) || $gateway->enabled !== 'yes' || empty($gateway->id)) {
                continue;
            }

            $enabled[] = (string) $gateway->id;

            if ($this->gateway_is_testing($gateway)) {
                $testing[] = (string) $gateway->id;
            }
        }

        return ['gateways_enabled' => $enabled, 'gateways_in_test_mode' => $testing];
    }

    private function gateway_is_testing($gateway)
    {
        if (isset($gateway->testmode) && in_array($gateway->testmode, [true, 'yes', '1', 1], true)) {
            return true;
        }

        if (! method_exists($gateway, 'get_option')) {
            return false;
        }

        foreach (['testmode', 'test_mode', 'sandbox', 'sandbox_on', 'sandbox_mode', 'test_mode_enabled'] as $key) {
            if (in_array($gateway->get_option($key, ''), [true, 'yes', '1', 1, 'on'], true)) {
                return true;
            }
        }

        foreach (['environment', 'mode'] as $key) {
            if (in_array($gateway->get_option($key, ''), ['test', 'testing', 'sandbox'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How orders are going, in numbers and times (UTC): when the last one
     * came through, how many did and how many failed in the last day (the
     * failed by gateway), and how many are waiting in each state with since
     * when the oldest has been. An order "came through" once it is paid for
     * or awaiting a payment made elsewhere: processing, on hold, completed.
     */
    private function shop_orders()
    {
        $through = ['processing', 'on-hold', 'completed'];
        $since = '>'.(time() - DAY_IN_SECONDS);
        $out = [];

        $last = wc_get_orders(['type' => 'shop_order', 'status' => $through, 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC']);
        $out['last_order_at'] = $this->order_time(is_array($last) && $last ? reset($last) : null);
        $out['orders_24h'] = $this->order_count(['status' => $through, 'date_created' => $since]);

        $failed = (array) wc_get_orders(['type' => 'shop_order', 'status' => ['failed'], 'date_created' => $since, 'limit' => 200, 'orderby' => 'date', 'order' => 'DESC']);
        $by_gate = [];
        foreach ($failed as $order) {
            $gateway = is_object($order) && method_exists($order, 'get_payment_method') ? (string) $order->get_payment_method() : '';
            $gateway = $gateway !== '' ? $gateway : 'unknown';
            $by_gate[$gateway] = (isset($by_gate[$gateway]) ? $by_gate[$gateway] : 0) + 1;
        }
        // Counted, not the orders fetched: those stop at 200, which a shop
        // whose payments have all begun failing passes in hours.
        $total = $this->order_count(['status' => ['failed'], 'date_created' => $since]);
        $out['orders_failed_24h'] = is_int($total) ? $total : count($failed);
        $out['orders_failed_24h_by_gateway'] = $by_gate;

        foreach (['pending', 'on-hold', 'processing'] as $status) {
            $key = 'orders_'.str_replace('-', '_', $status);
            $oldest = wc_get_orders(['type' => 'shop_order', 'status' => [$status], 'limit' => 1, 'orderby' => 'date', 'order' => 'ASC']);

            $out[$key] = $this->order_count(['status' => [$status]]);
            $out[$key.'_oldest_at'] = $this->order_time(is_array($oldest) && $oldest ? reset($oldest) : null);
        }

        return $out;
    }

    private function order_count(array $args)
    {
        $found = wc_get_orders(array_merge(['type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids'], $args));

        return is_object($found) && isset($found->total) ? (int) $found->total : 'undefined';
    }

    private function order_time($order)
    {
        if (! is_object($order) || ! method_exists($order, 'get_date_created')) {
            return 'undefined';
        }

        $created = $order->get_date_created();

        return is_object($created) && method_exists($created, 'getTimestamp') ? gmdate('Y-m-d H:i:s', $created->getTimestamp()) : 'undefined';
    }

    /**
     * WooCommerce's background queue (Action Scheduler), which sends its
     * emails, renews subscriptions and delivers webhooks: how many actions
     * are over an hour late, and how many failed in the last day.
     */
    private function shop_queue()
    {
        if (! class_exists('ActionScheduler') || ! class_exists('ActionScheduler_Store') || ! function_exists('as_get_datetime_object')) {
            return [];
        }

        $store = ActionScheduler::store();

        return [
            'scheduled_actions_past_due' => (int) $store->query_actions([
                'status' => ActionScheduler_Store::STATUS_PENDING,
                'date' => as_get_datetime_object('1 hour ago'),
                'date_compare' => '<=',
            ], 'count'),
            'scheduled_actions_failed_24h' => (int) $store->query_actions([
                'status' => ActionScheduler_Store::STATUS_FAILED,
                'modified' => as_get_datetime_object('24 hours ago'),
                'modified_compare' => '>=',
            ], 'count'),
        ];
    }

    /**
     * The theme's copies of WooCommerce's templates that are older than the
     * ones WooCommerce now ships, by file: what its own status report calls
     * outdated, and what breaks a cart or checkout after an update.
     */
    private function shop_templates()
    {
        $status = WC()->plugin_path().'/includes/admin/class-wc-admin-status.php';
        if (! class_exists('WC_Admin_Status') && file_exists($status)) {
            include_once $status;
        }

        if (! class_exists('WC_Admin_Status') || ! method_exists('WC_Admin_Status', 'scan_template_files') || ! method_exists('WC_Admin_Status', 'get_file_version')) {
            return [];
        }

        $core = WC()->plugin_path().'/templates/';
        $path = WC()->template_path();
        $outdated = [];

        foreach ((array) WC_Admin_Status::scan_template_files($core) as $file) {
            $theirs = null;
            foreach ([get_stylesheet_directory().'/'.$file, get_stylesheet_directory().'/'.$path.$file, get_template_directory().'/'.$file, get_template_directory().'/'.$path.$file] as $candidate) {
                if (file_exists($candidate)) {
                    $theirs = $candidate;
                    break;
                }
            }

            if ($theirs === null) {
                continue;
            }

            $core_version = WC_Admin_Status::get_file_version($core.$file);
            $theme_version = WC_Admin_Status::get_file_version($theirs);

            if ($core_version && (empty($theme_version) || version_compare($theme_version, $core_version, '<'))) {
                $outdated[] = (string) $file;
            }
        }

        return ['templates_outdated' => $outdated];
    }

    /**
     * How many published products are out of stock, and how many are down to
     * the shop's own "low stock" threshold: only where the shop keeps stock.
     */
    private function shop_stock()
    {
        if (get_option('woocommerce_manage_stock') !== 'yes' || ! function_exists('wc_get_products')) {
            return [];
        }

        global $wpdb;
        $out = [];

        $none = wc_get_products(['status' => 'publish', 'stock_status' => 'outofstock', 'limit' => 1, 'paginate' => true, 'return' => 'ids']);
        if (is_object($none) && isset($none->total)) {
            $out['products_out_of_stock'] = (int) $none->total;
        }

        if (! empty($wpdb->wc_product_meta_lookup)) {
            $low = max(1, absint(get_option('woocommerce_notify_low_stock_amount', 2)));
            $no = absint(get_option('woocommerce_notify_no_stock_amount', 0));

            $out['products_low_stock'] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} lookup
                 INNER JOIN {$wpdb->posts} posts ON posts.ID = lookup.product_id
                 WHERE posts.post_status = 'publish' AND posts.post_type IN ('product', 'product_variation')
                   AND lookup.stock_quantity IS NOT NULL AND lookup.stock_quantity <= %d AND lookup.stock_quantity > %d",
                $low,
                $no
            ));
        }

        return $out;
    }

    /**
     * How many of the shop's own webhooks WooCommerce has switched off,
     * which it does to one whose deliveries keep failing.
     */
    private function shop_webhooks()
    {
        if (! class_exists('WC_Data_Store')) {
            return [];
        }

        $counts = WC_Data_Store::load('webhook')->get_count_webhooks_by_status();

        return is_array($counts) ? ['webhooks_disabled' => isset($counts['disabled']) ? (int) $counts['disabled'] : 0] : [];
    }

    /* ---------------------- Updates ---------------------- */

    /**
     * WordPress lists the updates it knows of as of its last look at
     * WordPress.org, which WP-Cron makes twice a day: never, where cron does
     * not run (a password on the whole site, DISABLE_WP_CRON with no system
     * cron), so a release could go unreported for days. A list older than
     * UPDATE_LIST_MAX_AGE is looked up again here, before the report.
     *
     * The look can add to the report but never cost it. If it fails, the list
     * stays as it was, since WordPress keeps the updates it knew of. Whatever
     * it prints or throws is dropped, and its requests share
     * UPDATE_CHECK_SECONDS. Nothing in the request asks for it: it happens
     * only when the list is old, however often the report is asked for, and a
     * failed look counts as one, so the next is two hours on.
     */
    private function refresh_update_lists()
    {
        if (! function_exists('wp_update_plugins') || ! function_exists('wp_update_themes')) {
            return;
        }

        $deadline = microtime(true) + self::UPDATE_CHECK_SECONDS;

        // Each request may wait only for what time is left, and none starts
        // once it is gone: plugins with their own update servers ask them in
        // the same look, and are held to the same time.
        $limit = function ($args) use ($deadline) {
            $timeout = isset($args['timeout']) ? (float) $args['timeout'] : 5.0;
            $args['timeout'] = max(1.0, min($timeout, $deadline - microtime(true)));

            return $args;
        };
        $cutoff = function ($pre) use ($deadline) {
            return $pre === false && microtime(true) >= $deadline
                ? new WP_Error('spottlab_update_check_time', 'The update check ran out of time.')
                : $pre;
        };

        // Out of a cron run, WordPress looks again only once its list is 12
        // hours old. Shown the list without its time, it looks now. Only the
        // copy it reads is changed: the list and the updates in it are kept,
        // and it saves the time itself when it asks.
        $forget = [];
        foreach (['update_plugins', 'update_themes'] as $transient) {
            $forget[$transient] = function ($list) use (&$forget, $transient) {
                remove_filter('site_transient_'.$transient, $forget[$transient], PHP_INT_MAX);

                if (is_object($list)) {
                    $list = clone $list;
                    unset($list->last_checked);
                }

                return $list;
            };
        }

        add_filter('http_request_args', $limit, PHP_INT_MAX);
        add_filter('pre_http_request', $cutoff, PHP_INT_MAX);
        $level = ob_get_level();
        ob_start();

        try {
            foreach (['update_plugins' => 'wp_update_plugins', 'update_themes' => 'wp_update_themes'] as $transient => $check) {
                if (microtime(true) >= $deadline || $this->update_list_age($transient) < self::UPDATE_LIST_MAX_AGE) {
                    continue;
                }

                add_filter('site_transient_'.$transient, $forget[$transient], PHP_INT_MAX);
                $check();
            }
        } catch (Throwable $e) {
            // Another plugin's update code failing loses the look, not the report.
        } finally {
            // A notice WordPress prints when it can't reach WordPress.org
            // would land in front of the JSON and make it unreadable.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            foreach ($forget as $transient => $callback) {
                remove_filter('site_transient_'.$transient, $callback, PHP_INT_MAX);
            }
            remove_filter('http_request_args', $limit, PHP_INT_MAX);
            remove_filter('pre_http_request', $cutoff, PHP_INT_MAX);
        }
    }

    /**
     * Seconds since WordPress last looked for this list's updates, whether
     * or not the look got through.
     */
    private function update_list_age($transient)
    {
        $list = get_site_transient($transient);

        return is_object($list) && isset($list->last_checked) ? time() - (int) $list->last_checked : PHP_INT_MAX;
    }

    /**
     * Notes how each look at WordPress.org for updates went, whoever made it
     * (WP-Cron, wp-admin or the report), so the report can say when the list
     * last came in and why the latest look failed. WordPress keeps neither:
     * it saves the time before it asks, so a failed look passes for a fresh
     * one. When the secure request fails, WordPress tries over plain HTTP, so
     * the last answer is the one kept.
     */
    public function note_update_check($response, $context, $class, $args, $url)
    {
        if ($context !== 'response' || ! is_string($url)
            || ! preg_match('#^https?://api\.wordpress\.org/(plugins|themes)/update-check/#', $url, $match)) {
            return;
        }

        $kind = $match[1];
        $checks = $this->update_checks();
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

        if ($code === 200) {
            $checks[$kind] = ['ok_at' => time(), 'error' => null];
        } else {
            $error = is_wp_error($response) ? $response->get_error_message() : sprintf('WordPress.org answered with HTTP %d.', $code);
            $checks[$kind] = [
                'ok_at' => isset($checks[$kind]['ok_at']) ? $checks[$kind]['ok_at'] : null,
                'error' => substr(trim(wp_strip_all_tags((string) $error)), 0, 250),
            ];
        }

        update_site_option(self::UPDATE_CHECKS, $checks);
    }

    /**
     * @return array{plugins?: array{ok_at: int|null, error: string|null}, themes?: array{ok_at: int|null, error: string|null}}
     */
    private function update_checks()
    {
        $checks = get_site_option(self::UPDATE_CHECKS, []);

        return is_array($checks) ? $checks : [];
    }

    /**
     * When WordPress last got each list from WordPress.org (UTC), and why its
     * latest look failed, if it did. Until a look has been noted, as just
     * after this version is installed, WordPress's own time is all there is.
     */
    private function update_checks_report()
    {
        $checks = $this->update_checks();
        $report = [];

        foreach (['plugins' => 'update_plugins', 'themes' => 'update_themes'] as $kind => $transient) {
            if (isset($checks[$kind]) && is_array($checks[$kind])) {
                $at = isset($checks[$kind]['ok_at']) ? (int) $checks[$kind]['ok_at'] : null;
                $error = isset($checks[$kind]['error']) && is_string($checks[$kind]['error']) ? $checks[$kind]['error'] : null;
            } else {
                $age = $this->update_list_age($transient);
                $at = $age === PHP_INT_MAX ? null : time() - $age;
                $error = null;
            }

            $report[$kind] = [
                'checked_at' => $at ? gmdate('Y-m-d H:i:s', $at) : null,
                'error' => $error,
            ];
        }

        return $report;
    }

    /**
     * The newest release, for WordPress's own update check
     * (update_plugins_{hostname}, which the Update URI header asks for), so
     * it shows on the Plugins page and auto-updates if the site allows them.
     */
    public function offer_update($update, $plugin_data, $plugin_file)
    {
        if ($plugin_file !== plugin_basename(__FILE__) || ($plugin_data['UpdateURI'] ?? '') !== self::UPDATE_URI) {
            return $update;
        }

        $release = $this->latest_release();

        if ($release === null) {
            return $update;
        }

        return [
            'slug' => $this->slug(),
            'version' => $release['version'],
            'url' => self::UPDATE_URI,
            'package' => $release['package'],
            'requires' => $release['requires'],
            'requires_php' => $release['requires_php'],
            'tested' => $this->tested($release['tested']),
            'icons' => $this->icons(),
            // Carried to the download, which checks them again.
            'sha256' => $release['sha256'],
            'signature' => $release['signature'],
        ];
    }

    /**
     * Downloads an update of this plugin, and lets WordPress install it only
     * if it is the file that was signed. Any other update of it, or anything
     * else from these releases, is refused, never installed unchecked.
     */
    public function download_update($reply, $package, $upgrader, $hook_extra = [])
    {
        $ours = ($hook_extra['plugin'] ?? null) === plugin_basename(__FILE__)
            || (is_string($package) && strpos($package, self::UPDATE_URI.'/releases/download/') === 0);

        if ($reply !== false || ! $ours) {
            return $reply;
        }

        $updates = get_site_transient('update_plugins');
        $offer = is_object($updates) && isset($updates->response[plugin_basename(__FILE__)]) ? $updates->response[plugin_basename(__FILE__)] : null;

        if (! is_string($package) || ! is_object($offer) || ($offer->package ?? null) !== $package
            || ! $this->is_signed((string) ($offer->new_version ?? ''), (string) ($offer->sha256 ?? ''), (string) ($offer->signature ?? ''))) {
            return new WP_Error('spottlab_unsigned', 'This Spottlab connector update is not signed by Spottlab, so it was not installed.');
        }

        $file = download_url($package, 60);

        if (is_wp_error($file)) {
            return $file;
        }

        if (! hash_equals($offer->sha256, (string) hash_file('sha256', $file))) {
            @unlink($file);

            return new WP_Error('spottlab_tampered', 'The Spottlab connector download does not match its signed release, so it was not installed.');
        }

        return $file;
    }

    /**
     * Installs the update into the folder the plugin is in now, whatever it
     * was called, so WordPress keeps it active.
     */
    public function keep_folder($source, $remote_source, $upgrader, $hook_extra = [])
    {
        global $wp_filesystem;

        $folder = dirname(plugin_basename(__FILE__));

        if (($hook_extra['plugin'] ?? null) !== plugin_basename(__FILE__) || $folder === '.' || basename(untrailingslashit($source)) === $folder) {
            return $source;
        }

        $target = trailingslashit($remote_source).$folder.'/';

        return $wp_filesystem && $wp_filesystem->move($source, $target) ? $target : new WP_Error('spottlab_folder', 'The Spottlab connector update could not be put in place.');
    }

    /**
     * What "View details" shows, in place of a WordPress.org page this
     * plugin does not have.
     */
    public function plugin_information($result, $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? null) !== $this->slug()) {
            return $result;
        }

        $release = $this->latest_release();

        return (object) [
            'name' => 'Spottlab connector',
            'slug' => $this->slug(),
            'version' => $release['version'] ?? self::VERSION,
            'author' => '<a href="https://spottlab.com">Spottlab</a>',
            'homepage' => self::UPDATE_URI,
            'requires' => $release['requires'] ?? '',
            'requires_php' => $release['requires_php'] ?? '',
            'tested' => $release['tested'] ?? '',
            'download_link' => $release['package'] ?? '',
            'sections' => [
                'description' => '<p>Connects this site to <a href="https://spottlab.com">Spottlab</a>, so you hear as soon as it goes down, needs an update or is at risk.</p>',
                'changelog' => '<p><a href="'.esc_url(self::UPDATE_URI.'/releases').'">What changed, release by release</a></p>',
            ],
        ];
    }

    /**
     * "Tested up to: 7.1" means every 7.1.x, as WordPress.org reads it. But
     * Dashboard → Updates compares it with full versions, where 7.1 is older
     * than 7.1.3, and would call the update untested. So it is given as the
     * newest 7.1.x this site runs or is offered, as WordPress.org gives it.
     */
    private function tested($tested)
    {
        $branch = $tested;
        $versions = [get_bloginfo('version')];
        $core = get_site_transient('update_core');

        foreach (isset($core->updates) && is_array($core->updates) ? $core->updates : [] as $offer) {
            if (isset($offer->current) && is_string($offer->current)) {
                $versions[] = $offer->current;
            }
        }

        foreach ($versions as $version) {
            if ($branch !== '' && strpos($version.'.', $branch.'.') === 0 && version_compare($version, $tested, '>')) {
                $tested = $version;
            }
        }

        return $tested;
    }

    /**
     * The icon Dashboard → Updates shows beside this plugin: the one in its
     * own folder, so showing it fetches nothing from anyone. A copy installed
     * as the bare file has none, and keeps WordPress's plug.
     */
    private function icons()
    {
        return is_file(__DIR__.'/icon.svg') ? ['svg' => plugins_url('icon.svg', __FILE__)] : [];
    }

    /**
     * The plugin's slug as WordPress knows it: the folder it is in, or its
     * file's name if it sits in the plugins folder itself.
     */
    private function slug()
    {
        $folder = dirname(plugin_basename(__FILE__));

        return $folder === '.' ? basename(__FILE__, '.php') : $folder;
    }

    /**
     * The newest signed release, or null when there is none to be had: kept
     * six hours, or one after a failed look, so a site asks GitHub rarely.
     */
    private function latest_release()
    {
        $cached = get_site_transient(self::UPDATE_CACHE);

        if (is_array($cached) && array_key_exists('release', $cached)) {
            return $cached['release'];
        }

        $release = null;
        $response = wp_remote_get(self::UPDATE_URI.'/releases/latest/download/update.json', ['timeout' => 10]);

        if (! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $data = json_decode(wp_remote_retrieve_body($response), true);

            if (is_array($data)
                && is_string($data['version'] ?? null) && preg_match('/^\d+\.\d+\.\d+$/', $data['version'])
                && is_string($data['package'] ?? null) && $data['package'] === self::UPDATE_URI.'/releases/download/'.$data['version'].'/spottlab-connector.zip'
                && is_string($data['sha256'] ?? null) && is_string($data['signature'] ?? null)
                && $this->is_signed($data['version'], $data['sha256'], $data['signature'])) {
                $release = [
                    'version' => $data['version'],
                    'package' => $data['package'],
                    'sha256' => $data['sha256'],
                    'signature' => $data['signature'],
                    'requires' => is_string($data['requires'] ?? null) ? $data['requires'] : '',
                    'requires_php' => is_string($data['requires_php'] ?? null) ? $data['requires_php'] : '',
                    'tested' => is_string($data['tested'] ?? null) ? $data['tested'] : '',
                ];
            }
        }

        set_site_transient(self::UPDATE_CACHE, ['release' => $release], $release === null ? HOUR_IN_SECONDS : 6 * HOUR_IN_SECONDS);

        return $release;
    }

    /**
     * Whether Spottlab's release key signed this version as this file. The
     * version is in what is signed, so an old release cannot pass as new.
     */
    private function is_signed($version, $sha256, $signature)
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $sha256) || ! function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }

        $signature = base64_decode($signature, true);

        if ($signature === false || strlen($signature) !== 64) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, "spottlab-connector\n".$version."\n".$sha256, base64_decode(self::UPDATE_KEY));
        } catch (Throwable $e) {
            return false;
        }
    }

    /* ---------------------- Admin settings page ---------------------- */

    public function register_settings_page()
    {
        add_options_page(
            'Spottlab connector',
            'Spottlab connector',
            'manage_options',
            'spottlab-connector',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings()
    {
        register_setting('health_check_api', self::OPTION_TOKEN, [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => '',
        ]);
    }

    public function render_settings_page()
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        ?>
        <div class="wrap">
            <h1>Spottlab connector</h1>
            <form method="post" action="options.php">
                <?php settings_fields('health_check_api'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="health_token">Access token</label></th>
                        <td>
                            <input type="text" id="health_token" name="<?php echo esc_attr(self::OPTION_TOKEN); ?>"
                                   value="<?php echo esc_attr(get_option(self::OPTION_TOKEN, '')); ?>"
                                   class="regular-text" required placeholder="paste the token from the Spottlab dashboard">
                            <p class="description">
                                Paste the token from the Spottlab dashboard.
                            </p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}

new WP_Health_Check_Plugin;
