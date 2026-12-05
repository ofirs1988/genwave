<?php

namespace GenWavePlugin\Handlers;

if (!defined('ABSPATH')) {
    exit;
}

use GenWavePlugin\Core\AiAccess;
use GenWavePlugin\Core\ApiManager;
use GenWavePlugin\Core\Config;
use Exception;

/**
 * GenerationHandler - Handles AI content generation for posts/products
 *
 * Responsibilities:
 * - Single post/product content generation
 * - Marking content as converted
 * - Job ID generation
 * - Token usage tracking
 */
class GenerationHandler
{
    /** Result fields that hold plain text: a title or a short description, never HTML. */
    const PLAIN_TEXT_FIELDS = ['title', 'shortDescription', 'short_description', 'excerpt'];

    /**
     * Clean every string of the agent's results before it goes to the browser.
     *
     * The text is model output built from post content that a lower-privileged
     * author may have written. A description is HTML and goes through
     * wp_kses_post (no scripts, no event-handler attributes); a title or a short
     * description is plain text and has its tags removed, so an "&" in it is not
     * turned into an entity. Anything nested deeper than expected is dropped,
     * never passed through.
     *
     * @param mixed  $value The agent's results (nested arrays of strings and numbers).
     * @param string $field The array key the value sits under.
     * @param int    $depth Recursion guard.
     * @return mixed The same shape with cleaned strings.
     */
    private static function clean_generated($value, $field = '', $depth = 0)
    {
        if (is_string($value)) {
            if (in_array($field, self::PLAIN_TEXT_FIELDS, true)) {
                return self::plain_text($value, $field === 'title');
            }
            return wp_kses_post($value);
        }
        if (is_array($value)) {
            if ($depth >= 8) {
                return [];
            }
            foreach ($value as $key => $item) {
                // A list keeps the name of the field it belongs to.
                $value[$key] = self::clean_generated($item, is_string($key) ? $key : $field, $depth + 1);
            }
            return $value;
        }
        return is_scalar($value) || $value === null ? $value : null;
    }

    /**
     * A plain-text field (a title, a short description) with every tag removed.
     *
     * "Tom & Jerry", "5 < 6 and 8 > 7", "I <3 cats" and "100%Cashmere" come out
     * as written; "<b>Tom</b>" comes out as "Tom"; a script or style element
     * goes with its contents. The result never holds a "<" directly before a
     * letter, so it cannot open a tag: this value is also shown through
     * innerHTML on the AI writing page.
     *
     * @param string $value       The generated text.
     * @param bool   $single_line Whether line breaks become spaces (a title).
     * @return string
     */
    private static function plain_text($value, $single_line)
    {
        $lone = "\x02gw-lt\x03";
        $open = "\x02gw-lt-sp\x03";
        $value = str_replace([$lone, $open], '', (string) $value);

        // A "<" that cannot start a tag ("5 < 6", "I <3 cats") is text: keep it
        // away from the tag stripper, which would cut everything after it.
        $value = preg_replace('/<(?![a-zA-Z\/!?])/', $lone, $value);
        // A "<" before a letter with no ">" anywhere after it ("A<B & C") is text
        // too. It comes back as "< " so that it can never open a tag, wherever
        // the text is shown.
        $value = preg_replace('/<(?=[a-zA-Z\/!?][^>]*$)/', $open, (string) $value);

        // Real tags go, with the contents of script and style.
        $value = wp_strip_all_tags((string) $value, $single_line);

        $value = str_replace([$lone, $open], ['<', '< '], $value);
        // Whatever happened above, the result holds nothing that opens a tag.
        return trim((string) preg_replace('/<(?=[a-zA-Z\/!?])/', '< ', $value));
    }

    /**
     * A generation that failed: close its row, and give the user's daily
     * generation back only when it is certain the agent did not generate or
     * charge (the request never left, or the agent answered with an error).
     * After a timeout or an unexpected failure the agent may have done the work,
     * so the generation stays counted.
     *
     * @param int|null $request_id Row id in gen_requests, or null when none was written.
     * @param bool     $give_back  Whether nothing can have been charged.
     * @return void
     */
    private function fail_request($request_id, $give_back)
    {
        $this->close_request($request_id, 'failed');
        if ($give_back) {
            AiAccess::release();
        }
    }

    /**
     * Whether a failed HTTP call certainly never reached the agent.
     *
     * Only failures from before the request was sent: the host was not found,
     * the connection was refused or never opened, TLS could not be set up, or
     * WordPress blocked the request. Anything else (a read timeout, an empty or
     * broken reply) may have reached the agent, which may have generated and
     * charged.
     *
     * @param \WP_Error $error The transport error from wp_remote_post().
     * @return bool
     */
    private static function never_reached_agent($error)
    {
        if ($error->get_error_code() === 'http_request_not_executed') {
            return true;
        }
        $text = (string) $error->get_error_message();
        if (preg_match('/cURL error (6|7|35|58|59|60|77):/', $text)) {
            return true;
        }
        return (bool) preg_match('/cURL error 28: (Connection timed out|Resolving timed out|Failed to connect)/i', $text);
    }

    /**
     * Handle single content generation from metabox (Free plugin)
     *
     * @return void
     */
    public function handle_genwave_generate_single()
    {
        global $wpdb;
        $wp_request_id = null;
        $post_request_id = null;
        // True from the moment a generation is taken until the request is sent to
        // the agent: only in that window is it certain that nothing was charged.
        $give_back = false;

        try {
            // SECURITY: Verify nonce for CSRF protection
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'genwave_generate_nonce')) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log('Genwave Generate Single: Invalid nonce');
                }
                wp_send_json_error(['message' => __('Security verification failed. Please refresh the page and try again.', 'gen-wave')]);
                return;
            }

            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log('Genwave Generate Single: Function called');
            }

            // VALIDATION: Get and validate post ID
            $post_id = intval($_POST['post_id'] ?? 0);
            if (!$post_id || $post_id < 1) {
                wp_send_json_error(['message' => __('Valid Post ID is required', 'gen-wave')]);
                return;
            }

            // VALIDATION: Get and validate generation method
            $generation_method = isset($_POST['generation_method']) ? sanitize_text_field(wp_unslash($_POST['generation_method'])) : 'title';
            $allowed_methods = ['title', 'short_description', 'description'];
            if (!in_array($generation_method, $allowed_methods, true)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Invalid generation_method: {$generation_method}");
                }
                /* translators: %s: comma-separated list of allowed generation methods */
                wp_send_json_error(['message' => sprintf(__('Invalid generation method. Allowed: %s', 'gen-wave'), implode(', ', $allowed_methods))]);
                return;
            }

            // VALIDATION: Get and validate language - send as-is, Python handles mapping
            $language = isset($_POST['language']) ? sanitize_text_field(wp_unslash($_POST['language'])) : 'en';
            if (empty($language) || strlen($language) > 50) {
                wp_send_json_error(['message' => __('Invalid language parameter', 'gen-wave')]);
                return;
            }

            // VALIDATION: Get and validate content length
            $length = intval($_POST['length'] ?? 1000);
            if ($length < 100 || $length > 10000) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Invalid length: {$length}");
                }
                wp_send_json_error(['message' => __('Content length must be between 100 and 10000 characters', 'gen-wave')]);
                return;
            }

            // VALIDATION: Get and validate custom instructions
            $custom_instructions = isset($_POST['instructions']) ? sanitize_textarea_field(wp_unslash($_POST['instructions'])) : '';
            if (strlen($custom_instructions) > 1000) {
                wp_send_json_error(['message' => __('Instructions cannot exceed 1000 characters', 'gen-wave')]);
                return;
            }

            // VALIDATION: Verify the post exists and user has permission to edit it
            $post = get_post($post_id);
            if (!$post) {
                wp_send_json_error(['message' => __('Valid Post ID is required', 'gen-wave')]);
                return;
            }

            // Check if user can edit this post
            if (!current_user_can('edit_post', $post_id)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: User cannot edit post {$post_id}");
                }
                wp_send_json_error(['message' => __('You do not have permission to edit this post', 'gen-wave')]);
                return;
            }

            // Verify post type is allowed
            $allowed_post_types = ['post', 'product', 'page'];
            if (!in_array($post->post_type, $allowed_post_types, true)) {
                wp_send_json_error(['message' => __('Invalid post type', 'gen-wave')]);
                return;
            }

            // Every generation is charged to the connected account: the role the
            // administrator chose, and the site's daily number, decide who may spend.
            if (!AiAccess::userCan($post->post_type)) {
                wp_send_json_error(['message' => __('Your role cannot use AI writing on this site. Ask an administrator.', 'gen-wave')]);
                return;
            }
            // Taken now, one request at a time, and given back if the agent does no work.
            $taken = AiAccess::reserve();
            if ($taken === AiAccess::LIMIT_REACHED) {
                wp_send_json_error(['message' => __('This site reached today\'s limit for AI writing. Try again tomorrow, or ask an administrator to raise it.', 'gen-wave')]);
                return;
            }
            if ($taken !== AiAccess::TAKEN) {
                wp_send_json_error(['message' => __('AI writing is busy right now. Try again in a moment.', 'gen-wave')]);
                return;
            }
            $give_back = true;

            // Store current content before generation
            $current_content = '';
            if ($generation_method === 'title') {
                $current_content = $post->post_title;
            } elseif ($generation_method === 'short_description') {
                $current_content = $post->post_excerpt;
            } else {
                $current_content = $post->post_content;
            }

            // Initialize ApiManager
            $api_manager = new ApiManager();

            // Prepare post data for LiteLLM
            if (!empty($custom_instructions)) {
                if ($generation_method === 'title') {
                    $post_data = [
                        'id' => $post->ID,
                        'title' => $custom_instructions,
                        'content' => '',
                        'excerpt' => '',
                        'post_type' => $post->post_type ?: 'post'
                    ];
                } else {
                    $post_data = [
                        'id' => $post->ID,
                        'title' => $custom_instructions,
                        'content' => '',
                        'excerpt' => '',
                        'post_type' => $post->post_type ?: 'post'
                    ];
                }
            } else {
                $post_data = [
                    'id' => $post->ID,
                    'title' => $post->post_title ?: 'Untitled',
                    'content' => $post->post_content ?: '',
                    'excerpt' => $post->post_excerpt ?: '',
                    'post_type' => $post->post_type ?: 'post'
                ];
            }

            // Generate validated job_id
            $job_id = $this->generate_validated_job_id();
            if (!$job_id) {
                $this->fail_request(null, $give_back);
                wp_send_json_error(['message' => __('Failed to generate job ID. Please try again.', 'gen-wave')]);
                return;
            }

            // Insert record in wp_gen_requests
            $requests_table = $wpdb->prefix . 'gen_requests';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert for plugin data
            $inserted = $wpdb->insert(
                $requests_table,
                [
                    'job_id' => $job_id,
                    'user_id' => get_current_user_id(),
                    'type' => 'single',
                    'status' => 'pending',
                ],
                ['%s', '%d', '%s', '%s', '%s', '%s']
            );

            if (!$inserted) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Failed to insert request record: " . $wpdb->last_error);
                }
                $this->fail_request(null, $give_back);
                wp_send_json_error(['message' => __('Failed to create generation request', 'gen-wave')]);
                return;
            }

            $wp_request_id = $wpdb->insert_id;
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Inserted request record with ID: {$wp_request_id}, job_id: {$job_id}");
            }

            // Insert record in wp_gen_requests_posts
            $requests_posts_table = $wpdb->prefix . 'gen_requests_posts';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert for plugin data
            $post_inserted = $wpdb->insert(
                $requests_posts_table,
                [
                    'request_id' => $wp_request_id,
                    'post_id' => $post_id,
                    'generation_type' => $generation_method,
                    'is_converted' => 0,
                ],
                ['%d', '%d', '%s', '%d', '%s', '%s']
            );

            if (!$post_inserted) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Failed to insert post request: " . $wpdb->last_error);
                }
                $this->fail_request($wp_request_id, $give_back);
                wp_send_json_error(['message' => __('Failed to create post request', 'gen-wave')]);
                return;
            }

            $post_request_id = $wpdb->insert_id;
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Inserted post request with ID: {$post_request_id}");
            }

            // Call LiteLLM API
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("=== GEN WAVE: CALLING LITELLM ===");
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Post ID: " . $post_id);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Generation Method: " . $generation_method);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Language: " . $language);
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Length: " . $length);
                // Sizes only. The post text and the instructions never go to the log:
                // a draft or private post would be copied to a file with other readers.
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log(sprintf(
                    'Genwave: Post data sizes: title %d, content %d, excerpt %d, instructions %d',
                    strlen((string) ($post_data['title'] ?? '')),
                    strlen((string) ($post_data['content'] ?? '')),
                    strlen((string) ($post_data['excerpt'] ?? '')),
                    strlen((string) $custom_instructions)
                ));
            }

            // Get credentials for logging (encrypted)
            $encrypted_token = \GenWavePlugin\Core\Config::get('token');
            $encrypted_uidd = \GenWavePlugin\Core\Config::get('uidd');
            $license_key = \GenWavePlugin\Core\Config::get('license_key');

            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Has License Key: " . ($license_key ? 'YES' : 'NO'));
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Has Token: " . ($encrypted_token ? 'YES' : 'NO'));
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Has UIDD: " . ($encrypted_uidd ? 'YES' : 'NO'));
            }

            // Generate on the AGENT backend (8002), NOT the retired liteLLM (8001).
            // The anchor holds the credentials, so this works even when the agent
            // plugin isn't active. Charging happens on the backend (shared billing).
            $agent_base = defined('GENWAVE_AGENT_API_URL') && GENWAVE_AGENT_API_URL
                ? GENWAVE_AGENT_API_URL
                : 'https://agent.genwave.ai';
            $agent_is_local = preg_match('#(localhost|127\.0\.0\.1|\.local)#', $agent_base) === 1;

            // From here the agent may generate and charge, whatever comes back.
            $give_back = false;
            $agent_response = wp_remote_post(rtrim($agent_base, '/') . '/generate-single', [
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . \GenWavePlugin\Core\Config::get('token'),
                    'uidd'          => \GenWavePlugin\Core\Config::get('uidd'),
                    'license-key'   => $license_key,
                    'from-domain'   => ApiManager::getFromDomain(),
                ],
                'body' => wp_json_encode([
                    // The brain's field names (routes/sites.py): shortDescription, not
                    // short_description, which it would treat as a full description.
                    'field'        => $generation_method === 'short_description' ? 'shortDescription' : $generation_method,
                    'language'     => $language,
                    'instructions' => $custom_instructions,
                    'post'         => [
                        'title'     => $post_data['title'] ?? '',
                        'content'   => $post_data['content'] ?? '',
                        'excerpt'   => $post_data['excerpt'] ?? '',
                        'post_type' => $post_data['post_type'] ?? 'post',
                    ],
                ]),
                'timeout'   => 60,
                'sslverify' => !$agent_is_local,
                \GenWavePlugin\Core\AgentAuth::SIGN_ARG => true,
            ]);

            if (is_wp_error($agent_response)) {
                // A call that never connected did no work; any other failure may have.
                $this->fail_request($wp_request_id, self::never_reached_agent($agent_response));
                wp_send_json_error([
                    /* translators: %s: error message */
                    'message' => sprintf(__('Error generating content: %s', 'gen-wave'), sanitize_text_field($agent_response->get_error_message())),
                ]);
                return;
            }

            $code = wp_remote_retrieve_response_code($agent_response);
            $result = json_decode(wp_remote_retrieve_body($agent_response), true);

            if ($code !== 200 || !is_array($result) || empty($result['success'])) {
                // FastAPI puts errors under `detail`; our handler uses {error,message}.
                // The text comes from a remote service (and may carry a provider's
                // error), so it reaches the browser as plain text only.
                $msg = '';
                if (is_array($result)) {
                    $detail = $result['detail'] ?? null;
                    if (is_array($detail) && isset($detail['message'])) {
                        $msg = $detail['message'];
                    } elseif (is_string($detail)) {
                        // FastAPI's own errors are {"detail": "..."}, e.g. a refused signature.
                        $msg = $detail;
                    } elseif (isset($result['message'])) {
                        $msg = $result['message'];
                    }
                }
                $msg = is_scalar($msg) ? sanitize_text_field((string) $msg) : '';
                if ($msg === '') {
                    $msg = __('Generation failed', 'gen-wave');
                }
                // Give the generation back when the agent did no work: it wrote the
                // error itself (parsed JSON with its detail or message), or the
                // server in front of it could not reach it at all (502, 503 and
                // Cloudflare's 521-523: down or restarting). A gateway timeout
                // (504, 524) is different: the agent may still have finished.
                $from_agent = is_array($result) && (isset($result['detail']) || isset($result['message']) || isset($result['error']));
                $unreachable = in_array((int) $code, [502, 503, 521, 522, 523], true);
                $this->fail_request($wp_request_id, $from_agent || $unreachable);
                wp_send_json_error(['message' => $msg]);
                return;
            }

            // Clean the whole answer here, once, whatever its shape, so every screen
            // that shows it or puts it in an editor gets safe text.
            $result = self::clean_generated($result);

            // Sync the balance everywhere: the shared option the agent uses + the
            // anchor's own copy, so admin bar / dashboard / account all agree.
            $new_balance = is_array($result['results'] ?? null) ? ($result['results']['token_usage']['credits_balance'] ?? null) : null;
            if ($new_balance !== null && is_numeric($new_balance)) {
                update_option('aiaw_credits', (float) $new_balance);
                Config::set('credits', (float) $new_balance);
            }

            $this->close_request($wp_request_id, 'completed');

            // Return success with results (shape unchanged for the React UI).
            wp_send_json_success([
                'data' => $result,
                'job_id' => $job_id,
                'post_request_id' => $post_request_id
            ]);

        } catch (\Throwable $e) {
            // Throwable, not Exception: a TypeError on an unexpected answer must
            // also close the row and give the user's generation back.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log('Genwave Generate Single: Exception: ' . $e->getMessage());
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log('Genwave Generate Single: Stack trace: ' . $e->getTraceAsString());
            }
            $this->fail_request($wp_request_id, $give_back);
            wp_send_json_error([
                'message' => __('Generation failed', 'gen-wave'),
            ]);
        }
    }

    /**
     * Mark post as converted when user clicks Update button
     *
     * @return void
     */
    public function handle_mark_converted()
    {
        try {
            // SECURITY: Verify nonce for CSRF protection
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'genwave_mark_converted_nonce')) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log('Genwave Mark Converted: Invalid nonce');
                }
                wp_send_json_error(['message' => __('Security verification failed', 'gen-wave')]);
                return;
            }

            global $wpdb;

            // VALIDATION: Get and validate post_request_id
            $post_request_id = intval($_POST['post_request_id'] ?? 0);
            if (!$post_request_id || $post_request_id < 1) {
                wp_send_json_error(['message' => __('Valid Post request ID is required', 'gen-wave')]);
                return;
            }

            $requests_posts_table = $wpdb->prefix . 'gen_requests_posts';

            // VALIDATION: Verify the record exists and get post_id
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe (uses $wpdb->prefix)
            $record = $wpdb->get_row($wpdb->prepare(
                "SELECT id, post_id FROM {$requests_posts_table} WHERE id = %d",
                $post_request_id
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

            if (!$record) {
                // A failed read is not a bad id.
                wp_send_json_error(['message' => $wpdb->last_error !== ''
                    ? __('Failed to update conversion status', 'gen-wave')
                    : __('Valid Post request ID is required', 'gen-wave')]);
                return;
            }

            // VALIDATION: Check if user has permission to edit the associated post
            if (!current_user_can('edit_post', $record->post_id)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: User cannot edit post {$record->post_id} for request {$post_request_id}");
                }
                wp_send_json_error(['message' => __('You do not have permission to update this content', 'gen-wave')]);
                return;
            }

            // Update is_converted = 1 for this specific request
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update for plugin data
            $updated = $wpdb->update(
                $requests_posts_table,
                [
                    'is_converted' => 1,
                    'convert_time' => current_time('mysql'),
                ],
                ['id' => $post_request_id],
                ['%d', '%s'],
                ['%d']
            );

            if ($updated !== false) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Marked post_request_id {$post_request_id} as converted (is_converted=1)");
                }
                wp_send_json_success(['message' => __('Post marked as converted', 'gen-wave')]);
            } else {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Failed to mark post_request_id {$post_request_id} as converted");
                }
                wp_send_json_error(['message' => __('Failed to update conversion status', 'gen-wave')]);
            }

        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log('Genwave Mark Converted: Exception: ' . $e->getMessage());
            }
            // A fixed message: the exception text is never sent to the browser.
            wp_send_json_error(['message' => __('Failed to update conversion status', 'gen-wave')]);
        }
    }

    /**
     * Record how a generation request ended.
     *
     * The row is written as "pending" before the call to the agent; without this
     * it stayed pending for ever, whatever happened.
     *
     * @param int|null $request_id Row id in gen_requests (null when no row was written).
     * @param string   $status     'completed' or 'failed'.
     * @return void
     */
    private function close_request($request_id, $status)
    {
        global $wpdb;

        if (!$request_id) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update for plugin data
        $wpdb->update(
            $wpdb->prefix . 'gen_requests',
            ['status' => $status === 'completed' ? 'completed' : 'failed'],
            ['id' => (int) $request_id],
            ['%s'],
            ['%d']
        );
    }

    /**
     * Generate validated job_id (like Pro plugin)
     * Returns numeric job_id or false on failure
     *
     * @param int $max_attempts Maximum number of attempts to generate unique ID
     * @return string|false
     */
    private function generate_validated_job_id($max_attempts = 5)
    {
        global $wpdb;

        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            try {
                // A random 15-digit number (fits the BIGINT column and a JavaScript
                // number). The old id was the clock plus 0-9999: only 10,000 ids
                // existed at any moment, so rows left behind by one user could use
                // them all up and block generation for everyone else.
                $job_id = random_int(100000, 999999) . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);

                // Check for collision
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table query for plugin data
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}gen_requests WHERE job_id = %s",
                    $job_id
                ));

                if ($exists == 0) {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                        error_log("Genwave: Generated unique job_id: {$job_id}");
                    }
                    return $job_id;
                }

                // If collision detected, log and retry
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log("Genwave: Job ID collision detected ({$job_id}), attempt {$attempt}");
                }

            } catch (Exception $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                    error_log('Genwave: Error generating job_id: ' . $e->getMessage());
                }
            }
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
            error_log('Genwave: Failed to generate unique job_id after ' . $max_attempts . ' attempts');
        }
        return false;
    }

    /**
     * Save token usage for a job
     *
     * @param string $job_id Job ID
     * @param array $tokens_used Token usage data
     * @param float $token_charge Token charge amount
     * @return void
     */
    private function save_token_usage($job_id, $tokens_used, $token_charge)
    {
        global $wpdb;

        try {
            $token_usage_table = $wpdb->prefix . 'ai_pro_token_usage';

            // Insert token usage record
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert for plugin data
            $wpdb->insert(
                $token_usage_table,
                [
                    'job_id' => $job_id,
                    'user_id' => get_current_user_id(),
                    'input_tokens' => $tokens_used['input_tokens'] ?? 0,
                    'output_tokens' => $tokens_used['output_tokens'] ?? 0,
                    'total_tokens' => $tokens_used['total_tokens'] ?? 0,
                    'token_charge' => $token_charge,
                ],
                ['%s', '%d', '%d', '%d', '%d', '%f', '%s']
            );
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log("Genwave: Inserted token usage for job_id '{$job_id}'");
            }

        } catch (Exception $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only
                error_log('Genwave: Failed to save token usage: ' . $e->getMessage());
            }
        }
    }
}
