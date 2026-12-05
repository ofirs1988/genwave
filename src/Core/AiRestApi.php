<?php

namespace GenWavePlugin\Core;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

class AiRestApi extends WP_REST_Controller
{
    protected static $instance = null; // Instance holder
    protected $namespace = 'gen-wave/v1'; // Namespace definition
    protected $base = 'responses'; // Base route

    public function __construct()
    {
        if (self::$instance) {
            return; // If already instantiated, do nothing
        }
        self::$instance = $this; // Set instance
        add_action('rest_api_init', [$this, 'register_genwave_route']);

        // Keep our own routes reachable when a security plugin restricts the REST
        // API site-wide (very common). Runs late so it clears another plugin's
        // denial; each of our routes still enforces its own permission_callback.
        add_filter('rest_authentication_errors', [$this, 'allow_own_routes_through'], 9999);

        // Flush rewrite rules once after plugin update (temporary)
        if (!get_option('genwave_rest_api_flushed_v2')) {
            add_action('init', function() {
                flush_rewrite_rules();
                update_option('genwave_rest_api_flushed_v2', true);
            });
        }
    }

    /**
     * Let Genwave's own REST namespace through a site-wide REST API block.
     *
     * Many security plugins/snippets deny unauthenticated REST access by returning
     * a WP_Error from `rest_authentication_errors`. That also blocks our bootstrap
     * (the verify-domain challenge) and the signed agent calls — which carry their
     * OWN HMAC/signature auth and never rely on a WordPress login. We ONLY clear an
     * existing denial, and ONLY for the `gen-wave/v1` namespace; every route still
     * runs its own permission_callback afterwards, so nothing is actually loosened.
     *
     * Two things are never cleared (1.2.2):
     *  - core's own cookie check (`rest_cookie_invalid_nonce`): with a wrong nonce
     *    WordPress keeps the cookie user logged in and only this error stops the
     *    request, so clearing it turned any cookie request into a CSRF;
     *  - anything that is not our route. The route is the one WordPress parsed
     *    (`rest_route`), not a substring of the raw URI: a query string such as
     *    `/wp-json/wp/v2/users?x=/wp-json/gen-wave/v1/` used to count as ours.
     *
     * @param mixed $result null (no auth attempted), true (allowed) or WP_Error/false (denied).
     * @return mixed
     */
    public function allow_own_routes_through($result)
    {
        // Not a denial → leave it exactly as it is.
        if (!is_wp_error($result) && $result !== false) {
            return $result;
        }

        // Core's cookie authentication said no: that answer stands.
        if (is_wp_error($result) && in_array('rest_cookie_invalid_nonce', $result->get_error_codes(), true)) {
            return $result;
        }

        if (!$this->is_own_route($this->current_rest_route())) {
            return $result;
        }

        // The denial came from another plugin. When it answered before core's
        // cookie step (priority 100), that step returned early: it neither
        // checked the REST nonce nor dropped the logged-in user. Clearing the
        // denial would then serve a request that carries only a login cookie as
        // that user, so the cookie step is done here, the way core does it.
        switch ($this->nonce_state()) {
            case 'missing':
                // No nonce: go on as a logged-out visitor (public routes still work).
                wp_set_current_user(0);
                return true;
            case 'invalid':
                return $this->nonce_error();
            default:
                return true;
        }
    }

    /**
     * Where a logged-in request stands on the REST nonce.
     *
     * One rule for the filter above and for the administrator routes: a user
     * who is logged in by the login cookie needs a valid REST nonce.
     *
     * @return string 'not_needed' | 'ok' | 'missing' | 'invalid'
     */
    private function nonce_state(): string
    {
        if (!$this->is_cookie_user()) {
            return 'not_needed';
        }
        $nonce = $this->request_nonce();
        if ($nonce === null) {
            return 'missing';
        }
        return wp_verify_nonce($nonce, 'wp_rest') ? 'ok' : 'invalid';
    }

    /**
     * Whether the current user is logged in by the WordPress login cookie that
     * came with this request.
     *
     * Only that case needs the nonce: the browser adds the cookie by itself, so
     * another site could cause the request. A request authenticated by an
     * application password, a token or a signature carries a credential of its
     * own. The cookie is validated here, not read from core's
     * $wp_rest_auth_cookie, which only holds the result of the last cookie
     * check any code ran.
     */
    private function is_cookie_user(): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }
        if (function_exists('rest_get_authenticated_app_password') && rest_get_authenticated_app_password() !== null) {
            return false;
        }
        return (int) wp_validate_auth_cookie('', 'logged_in') === get_current_user_id();
    }

    /** The answer to a wrong or missing nonce, never cached (as core does for its own). */
    private function nonce_error(): WP_Error
    {
        add_filter('rest_send_nocache_headers', '__return_true', 20);
        return new WP_Error('rest_cookie_invalid_nonce', __('Cookie check failed', 'gen-wave'), ['status' => 403]);
    }

    /**
     * The REST nonce sent with the request, exactly as core's
     * rest_cookie_check_errors() picks it: _wpnonce when it is present (even
     * empty), otherwise the X-WP-Nonce header, otherwise none.
     *
     * @return string|null Null when no nonce was sent at all.
     */
    private function request_nonce()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this IS the nonce being read for verification
        if (isset($_REQUEST['_wpnonce'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return is_string($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '';
        }
        if (isset($_SERVER['HTTP_X_WP_NONCE'])) {
            return sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE']));
        }
        return null;
    }

    /** The REST route WordPress is serving (e.g. "/gen-wave/v1/verify-domain"), or ''. */
    private function current_rest_route(): string
    {
        if (isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) && !empty($GLOBALS['wp']->query_vars['rest_route'])) {
            return (string) $GLOBALS['wp']->query_vars['rest_route'];
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route match, no state change
        if (isset($_GET['rest_route']) && is_string($_GET['rest_route'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return sanitize_text_field(wp_unslash($_GET['rest_route']));
        }
        return '';
    }

    /** Whether a REST route is in this plugin's namespace (the route itself, never its query). */
    public function is_own_route(string $route): bool
    {
        $route = '/' . ltrim($route, '/');
        return strpos($route, '/' . $this->namespace . '/') === 0;
    }

    /**
     * Admin-only permission for the responses endpoints (POST /responses,
     * GET /response-data, GET /converting-products).
     */
    public function check_admin_permission($request)
    {
        // Check if user is logged in and is admin
        if (is_user_logged_in() && current_user_can('manage_options')) {
            // A login cookie is never enough for these routes: the REST nonce must
            // be valid too. The same rule as allow_own_routes_through(), checked
            // at the route as well so it holds whatever the filter chain did.
            $state = $this->nonce_state();
            if ($state === 'missing' || $state === 'invalid') {
                return $this->nonce_error();
            }
            return true;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
            error_log('REST API Auth: Unauthorized - logged_in: ' . (is_user_logged_in() ? 'yes' : 'no') . ', is_admin: ' . (current_user_can('manage_options') ? 'yes' : 'no'));
        }
        return new WP_Error('rest_forbidden', __('You do not have permission to access this endpoint', 'gen-wave'), ['status' => 403]);
    }

    public function register_genwave_route()
    {
        register_rest_route($this->namespace, '/' . $this->base, [
            'methods' => 'POST',
            'callback' => [$this, 'handle_post_response'],
            // SECURITY (G9): writes site-wide rows into the responses table for any
            // post id, so it is admin-only like the endpoints that read them back.
            // Nothing in the plugin calls it; edit_posts let any author write rows.
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        register_rest_route($this->namespace, '/response-data', [
            'methods' => 'GET',
            'callback' => [$this, 'getResponseData'],
            // SECURITY (F4): this returns site-wide AI response data / post content
            // for the admin review dashboard. It must be admin-only — is_user_logged_in()
            // let any subscriber read arbitrary private/draft post content (IDOR).
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        register_rest_route($this->namespace, '/converting-products', [
            'methods' => 'GET',
            'callback' => [$this, 'getConvertingProducts'],
            'permission_callback' => [$this, 'check_admin_permission'], // SECURITY: Admin only
        ]);

        // Domain verification endpoint - public access for Laravel to verify plugin is active
        register_rest_route($this->namespace, '/verify-domain', [
            'methods' => 'GET',
            'callback' => [$this, 'verifyDomainEndpoint'],
            'permission_callback' => '__return_true', // Public endpoint
        ]);
    }

    public function handle_post_response(WP_REST_Request $request)
    {
        // Retrieve the data from the request
        $data = $request->get_json_params();
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log,WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Debug mode only
            error_log(print_r($data, true));
        }
        if($data){
            if (array_key_exists('response', $data)) {
                // Decode the response from the server
                $response = json_decode($data['response']);
                if($response){
                    global $wpdb;
                    $table_name_posts = $wpdb->prefix . 'gen_requests_posts';

                    foreach ($response as $key => $item) {
                        // Prepare the data
                        $postId = $key; // The key from the object


                        // Convert the object to JSON
                        $additionalContentJson = json_encode($item);

                        // Check if record exists
                        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe (uses $wpdb->prefix)
                        $existing = $wpdb->get_var($wpdb->prepare(
                            "SELECT id FROM {$table_name_posts} WHERE post_id = %d AND request_id = %d",
                            $postId,
                            $item->request_id
                        ));
                        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter


                        if ($existing) {
                            // Update existing record
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update for plugin data
                            $result = $wpdb->update(
                                $table_name_posts,
                                [
                                    'additional_content' => $additionalContentJson,
                                    'get_response' => 1,
                                    'ai' => 2,
                                    'updated_at' => current_time('mysql'),
                                ],
                                [
                                    'post_id' => $postId,
                                    'request_id' => $item->request_id,
                                ]
                            );
                        } else {
                            // Insert new record
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert for plugin data
                            $result = $wpdb->insert(
                                $table_name_posts,
                                [
                                    'post_id' => $postId,
                                    'request_id' => $item->request_id,
                                    'additional_content' => $additionalContentJson,
                                    'get_response' => 1,
                                    'ai' => 2,
                                    'updated_at' => current_time('mysql'),
                                    'created_at' => current_time('mysql'),
                                ]
                            );
                        }

                        // Check for database errors
                        if ($wpdb->last_error) {
                            if (defined('WP_DEBUG') && WP_DEBUG) {
                                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                                error_log('API Error: Database error: ' . $wpdb->last_error);
                            }
                        }
                    }

                    return new WP_REST_Response(['success' => true, 'message' => __('Response data saved successfully', 'gen-wave')], 200);
                } else {
                    return new WP_REST_Response(['error' => __('Invalid JSON in response', 'gen-wave')], 400);
                }
            } else {
                return new WP_REST_Response(['error' => __('Missing response key in data', 'gen-wave')], 400);
            }
        }

        return new WP_REST_Response(['error' => __('No data received', 'gen-wave')], 400);
    }

    public function getResponseData(WP_REST_Request $request)
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'gen_requests_posts';
        $requests_table = $wpdb->prefix . 'gen_requests';

        // Get filter parameters
        $status = $request->get_param('status') ?: 'pending'; // pending / applied / declined / all
        $post_type = $request->get_param('post_type') ?: 'all'; // all / product / post
        $date_from = $request->get_param('date_from');
        $date_to = $request->get_param('date_to');
        $job_id = $request->get_param('job_id'); // Filter by specific job_id

        // Build WHERE conditions
        $where_conditions = ["rp.get_response = 1"];

        // Status filter
        if ($status === 'pending') {
            $where_conditions[] = "rp.is_converted = 0 AND rp.deleted_at IS NULL";
        } elseif ($status === 'applied') {
            $where_conditions[] = "rp.is_converted = 1 AND rp.deleted_at IS NULL";
        } elseif ($status === 'declined') {
            $where_conditions[] = "rp.deleted_at IS NOT NULL";
        } elseif ($status === 'all') {
            // No additional filter for all
        }

        // Date filter
        if ($date_from) {
            $where_conditions[] = $wpdb->prepare("rp.created_at >= %s", $date_from);
        }
        if ($date_to) {
            $where_conditions[] = $wpdb->prepare("rp.created_at <= %s", $date_to . ' 23:59:59');
        }

        // Job ID filter - join with gen_requests table
        $join_clause = "";
        if ($job_id) {
            $join_clause = "INNER JOIN {$requests_table} r ON rp.request_id = r.id";
            $where_conditions[] = $wpdb->prepare("r.job_id = %s", $job_id);
        }

        $where_clause = implode(' AND ', $where_conditions);

        // Get all unique post IDs with responses first, with better ordering
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Dynamic WHERE conditions already use $wpdb->prepare() for user inputs, table names from $wpdb->prefix
        $post_ids_query = "
            SELECT DISTINCT rp.post_id
            FROM {$table_name} rp
            {$join_clause}
            WHERE {$where_clause}
            ORDER BY (SELECT MAX(created_at) FROM {$table_name} t2 WHERE t2.post_id = rp.post_id) DESC
        ";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query built with prepared conditions above
        $post_ids = $wpdb->get_col($post_ids_query);


        if (empty($post_ids)) {
            return new WP_REST_Response([], 200);
        }

        $result = [];

        // Build WHERE clause for individual post queries (without the rp. prefix for simple queries)
        $simple_where_conditions = ["get_response = 1"];
        if ($status === 'pending') {
            $simple_where_conditions[] = "is_converted = 0 AND deleted_at IS NULL";
        } elseif ($status === 'applied') {
            $simple_where_conditions[] = "is_converted = 1 AND deleted_at IS NULL";
        } elseif ($status === 'declined') {
            $simple_where_conditions[] = "deleted_at IS NOT NULL";
        }
        if ($date_from) {
            $simple_where_conditions[] = $wpdb->prepare("created_at >= %s", $date_from);
        }
        if ($date_to) {
            $simple_where_conditions[] = $wpdb->prepare("created_at <= %s", $date_to . ' 23:59:59');
        }

        // For job_id filter, we need to filter by request_id
        $request_ids_for_job = [];
        if ($job_id) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe (uses $wpdb->prefix)
            $request_ids_for_job = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$requests_table} WHERE job_id = %s",
                $job_id
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if (!empty($request_ids_for_job)) {
                $simple_where_conditions[] = "request_id IN (" . implode(',', array_map('intval', $request_ids_for_job)) . ")";
            }
        }

        $simple_where_clause = implode(' AND ', $simple_where_conditions);

        // For each unique post ID
        foreach ($post_ids as $post_id) {
            // Get post details
            $post = get_post($post_id);
            if (!$post) {
                continue;
            }

            // Filter by post type if specified
            if ($post_type !== 'all' && $post->post_type !== $post_type) {
                continue;
            }

            // Get all updates for this post with same filters
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name safe, post_id is integer, conditions use prepare()
            $updates = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table_name} WHERE post_id = %d AND {$simple_where_clause} ORDER BY created_at DESC",
                intval($post_id)
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter


            // Process each update to decode additional_content
            foreach ($updates as &$update) {
                if (!empty($update->additional_content)) {
                    $decoded_content = json_decode($update->additional_content, true);
                    if ($decoded_content) {
                        $update->additional_content_decoded = $decoded_content;
                    } else {
                    }
                } else {
                }
            }

            // Skip posts with no valid updates
            if (empty($updates)) {
                continue;
            }

            // Get the most recent created_at timestamp from updates
            $created_at = !empty($updates) ? $updates[0]->created_at : null;

            // Add to result array
            $result[] = [
                'post_id' => (int)$post_id,
                'product_name' => $post->post_title,
                'description' => $post->post_content,
                'post_type' => $post->post_type, // Add post_type for frontend field mapping
                'created_at' => $created_at,
                'updates' => $updates
            ];
        }


        return new WP_REST_Response($result, 200);
    }

    public function getConvertingProducts(WP_REST_Request $request)
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'gen_requests_posts';

        // Get all products that have received AI responses (both converted and not converted)
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe (uses $wpdb->prefix)
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.* FROM {$table_name} t WHERE t.get_response = %d ORDER BY t.created_at DESC",
                1
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        // Process each result to decode additional_content and extract AI description
        foreach ($results as &$result) {
            $result->new = '';

            if (!empty($result->additional_content)) {
                $decoded_content = json_decode($result->additional_content, true);
                if ($decoded_content && isset($decoded_content['description'])) {
                    $result->new = $decoded_content['description'];
                } else {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                        error_log("Failed to decode additional_content for post {$result->post_id}: " . substr($result->additional_content, 0, 100));
                    }
                }
            }
        }

        return new WP_REST_Response($results, 200);
    }

    /**
     * Domain verification endpoint for the Genwave panel.
     *
     * Challenge-response: ?challenge=VALUE&connect_nonce=ONE_TIME_VALUE
     * Returns challenge_response = HMAC-SHA256(VALUE, license_key). Because the
     * HMAC is keyed with the site's stored license key, a correct response proves
     * BOTH that the Genwave plugin runs on this exact domain AND that it holds the
     * matching license, without ever transmitting the key. The panel recomputes
     * the same HMAC from its own copy of the key and compares.
     *
     * connect_nonce is the one-time value this site sent to the panel with its
     * own connect or disconnect request (AgentAuth::openChallenge). A challenge
     * without it, or with any other value, is refused (1.3.7).
     *
     * Endpoint: GET /wp-json/gen-wave/v1/verify-domain
     */
    public function verifyDomainEndpoint(WP_REST_Request $request)
    {
        $challenge = $request->get_param('challenge');
        $token = $request->get_param('token');

        // Secure challenge-response — proves domain control + key possession.
        // Answered only while this site is itself connecting or disconnecting
        // (AgentAuth::openChallenge, 1.2.2), and only for the request this site
        // sent: the challenge must bring back the one-time value of that request
        // (connect_nonce). Otherwise anyone holding the license key could have
        // the panel "connect" this site for them and receive its signing key.
        if (!empty($challenge)) {
            $nonce = $request->get_param('connect_nonce');
            if (!is_string($nonce) || !AgentAuth::acceptChallenge($nonce)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('This site is not connecting right now. Connect it from its Genwave settings.', 'gen-wave')
                ], 403);
            }
            $licenseKey = Config::get('license_key');
            if (empty($licenseKey)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => __('Plugin is not configured with a license key', 'gen-wave')
                ], 409);
            }

            return new WP_REST_Response([
                'success' => true,
                'message' => __('Genwave plugin is active', 'gen-wave'),
                'challenge_response' => hash_hmac('sha256', (string) $challenge, (string) $licenseKey),
                'domain' => get_site_url(),
                'verified_at' => current_time('mysql')
            ], 200);
        }

        // The legacy token echo (retired account.genwave.ai flow) is gone (1.2.2): it
        // repeated any token back, so anyone could "verify" any site with it.
        unset($token);
        return new WP_REST_Response([
            'success' => false,
            'message' => __('A verification challenge is required', 'gen-wave')
        ], 400);
    }
}
