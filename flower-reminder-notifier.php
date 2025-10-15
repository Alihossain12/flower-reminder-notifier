<?php
/**
 * Plugin Name: Flower Reminder Notifier
 * Description: Accepts Name + Email + Phone + Multiple Dates + Individual Notes; emails reminders 2 days before each date.
 * Version: 1.8.4
 * Author: Mak tech solution
 */

if (!defined('ABSPATH')) exit;

class Flower_Reminder_Notifier {
    const TABLE = 'flower_reminders';
    const CRON_HOOK = 'frn_send_due_reminders';
    const OPTION_SEND_HOUR = 'frn_send_hour';

    public function __construct() {
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);

        add_shortcode('flower_reminder_form', [$this, 'render_form']);
        add_action('init', [$this, 'handle_form_submit']);
        add_action(self::CRON_HOOK, [$this, 'process_reminders']);
        add_action('wp_enqueue_scripts', [$this, 'conditionally_enqueue_scripts']);
    }

    public function conditionally_enqueue_scripts() {
        global $post;
        if (isset($post->post_content) && has_shortcode($post->post_content, 'flower_reminder_form')) {
            wp_enqueue_style('jquery-ui-css', 'https://code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css');
            wp_enqueue_script('jquery');
            wp_enqueue_script('jquery-ui-core');
            wp_enqueue_script('jquery-ui-datepicker');
        }
    }

    public function activate() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS `$table` (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_name VARCHAR(255) NULL,
            user_email VARCHAR(255) NOT NULL,
            user_phone VARCHAR(50) NULL,
            event_date DATE NOT NULL,
            note TEXT NULL,
            created_at DATETIME NOT NULL,
            emailed_reminder TINYINT(1) NOT NULL DEFAULT 0,
            INDEX(event_date),
            INDEX(emailed_reminder),
            INDEX(user_email)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        if (!get_option(self::OPTION_SEND_HOUR)) update_option(self::OPTION_SEND_HOUR, 9);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            $hour = (int) get_option(self::OPTION_SEND_HOUR, 9);
            wp_schedule_event($this->next_timestamp_at_hour($hour), 'daily', self::CRON_HOOK);
        }
    }

    public function deactivate() {
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
    }

    private function next_timestamp_at_hour($hour = 9) {
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $run = new DateTimeImmutable($now->format('Y-m-d') . sprintf(' %02d:00:00', $hour), $tz);
        if ($run <= $now) $run = $run->modify('+1 day');
        return $run->getTimestamp() - $tz->getOffset($run);
    }

    public function render_form() {
        $current_email = is_user_logged_in() ? wp_get_current_user()->user_email : '';
        $ok = isset($_GET['frn']) && $_GET['frn'] === 'ok';
        $err = isset($_GET['frnerr']) ? sanitize_text_field($_GET['frnerr']) : '';

        ob_start(); ?>
        <div class="frn-wrapper" style="max-width:560px;margin:20px auto;font-family:Arial,sans-serif">
            <?php if ($ok): ?>
                <div style="padding:12px;border-left:5px solid #46b450;background:#e7f7ec;margin-bottom:16px;">
                    ✅ Reminder saved. We’ll email you 2 days before your selected dates.
                </div>
            <?php endif; ?>
            <?php if (!empty($err)): ?>
                <div style="padding:12px;border-left:5px solid #dc3232;background:#fdecea;margin-bottom:16px;">
                    ⚠️ <?php echo esc_html($err); ?>
                </div>
            <?php endif; ?>

            <form method="post" class="frn-form" style="background:#fafafa;padding:20px;border:1px solid #ddd;border-radius:8px;">
                <?php wp_nonce_field('frn_submit', 'frn_nonce'); ?>

                <p><label style="font-weight:bold;">Name <span style="color:red">*</span></label><br>
                    <input type="text" name="frn_name" required style="width:100%;padding:10px;margin-top:6px;border:1px solid #ccc;border-radius:4px;">
                </p>

                <p><label style="font-weight:bold;">Email <span style="color:red">*</span></label><br>
                    <input type="email" name="frn_email" required value="<?php echo esc_attr($current_email); ?>" style="width:100%;padding:10px;margin-top:6px;border:1px solid #ccc;border-radius:4px;">
                </p>

                <p><label style="font-weight:bold;">Phone Number</label><br>
                    <input type="tel" name="frn_phone" placeholder="e.g. +1XXXXXXXXX" style="width:100%;padding:10px;margin-top:6px;border:1px solid #ccc;border-radius:4px;">
                </p>

                <p><label style="font-weight:bold;">Event Dates <span style="color:red">*</span></label><br>
                    <button type="button" id="frn_add_date" style="margin-bottom:8px;background:#000;color:#fff;padding:6px 16px;border:none;border-radius:20px;cursor:pointer;">Add Date</button>
                    <div id="frn_dates_container"></div>
                    <small style="color:#666;">Select one or more dates (at least 2 days from today).</small>
                </p>

                <div id="frn_notes_container"></div>

                <input type="hidden" name="frn_redirect" value="<?php echo esc_url((is_ssl() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']); ?>">

                <p style="text-align:center;">
                    <button type="submit" name="frn_submit" style="background:#000;color:#fff;padding:12px 28px;border:none;border-radius:25px;cursor:pointer;font-size:16px;">
                        Subscribe Now
                    </button>
                </p>
                <p style="text-align:center;color:#888;font-size:13px;">We’ll email you 2 days before your selected dates.</p>
            </form>
        </div>

        <script>
        jQuery(document).ready(function($){
            var dateIndex = 0;

            $('#frn_add_date').off('click').on('click', function(){
                // Only one field per click
                var html = '<div class="frn_date_wrapper" style="margin-bottom:12px;padding:10px;border:1px solid #ddd;border-radius:6px;position:relative;">'+
                    '<input type="text" name="frn_date['+dateIndex+']" class="frn_date_input" style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;" placeholder="Select date">'+
                    '<button type="button" class="frn_remove_date" style="position:absolute;top:6px;right:6px;background:#dc3232;color:#fff;border:none;padding:4px 8px;border-radius:4px;cursor:pointer;">Remove</button>'+
                '</div>';
                $('#frn_dates_container').append(html);

                var $input = $('#frn_dates_container .frn_date_wrapper').last().find('.frn_date_input');

                if(typeof $input.datepicker === 'function'){
                    $input.datepicker({
                        dateFormat: "yy-mm-dd",
                        minDate: 2,
                        onSelect: function(dateText){
                            $('#frn_notes_container p.frn_note_wrapper[data-date="'+dateText+'"]').remove();
                            var noteHtml = '<p class="frn_note_wrapper" data-date="'+dateText+'"><label style="font-weight:bold;">Note for '+dateText+'</label><br>'+
                                '<textarea name="frn_note['+dateText+']" rows="2" style="width:100%;padding:10px;margin-top:6px;border:1px solid #ccc;border-radius:4px;"></textarea></p>';
                            $('#frn_notes_container').append(noteHtml);
                        }
                    });
                }

                dateIndex++;
            });

            $(document).on('click', '.frn_remove_date', function(){
                var $wrapper = $(this).closest('.frn_date_wrapper');
                var dateVal = $wrapper.find('.frn_date_input').val();
                if(dateVal){
                    $('#frn_notes_container p.frn_note_wrapper[data-date="'+dateVal+'"]').remove();
                }
                $wrapper.remove();
            });
        });
        </script>
        <?php
        return ob_get_clean();
    }

    public function handle_form_submit() {
        if (!isset($_POST['frn_submit'])) return;
        if (!isset($_POST['frn_nonce']) || !wp_verify_nonce($_POST['frn_nonce'], 'frn_submit')) return;

        $name  = sanitize_text_field($_POST['frn_name'] ?? '');
        $email = sanitize_email($_POST['frn_email'] ?? '');
        $phone = sanitize_text_field($_POST['frn_phone'] ?? '');
        $notes_input = $_POST['frn_note'] ?? [];

        if (!$name || !$email || empty($notes_input)) $this->redirect_with_error('Missing required fields.');
        if (!is_email($email)) $this->redirect_with_error('Please enter a valid email address.');

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $tz = wp_timezone();
        $today = new DateTimeImmutable('today', $tz);
        $minDate = $today->modify('+2 days');

        foreach ($notes_input as $date => $note_for_date) {
            $selected = DateTimeImmutable::createFromFormat('Y-m-d', $date, $tz);
            if (!$selected || $selected < $minDate) continue;

            $note_for_date = sanitize_text_field($note_for_date);

            $exists = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE user_email=%s AND event_date=%s",
                $email, $date
            ));
            if ($exists > 0) continue;

            $wpdb->insert($table, [
                'user_name'        => $name,
                'user_email'       => $email,
                'user_phone'       => $phone,
                'event_date'       => $date,
                'note'             => $note_for_date,
                'created_at'       => current_time('mysql'),
                'emailed_reminder' => 0,
            ], ['%s','%s','%s','%s','%s','%s','%d']);
        }

        wp_mail($email, 'Reminder Saved ✔', "Hi {$name},\nWe’ll email you 2 days before each selected date.\n\nThanks!", $this->mail_headers());
        wp_mail(get_option('admin_email'), "New Reminder Saved by {$name}", "User: {$name}\nEmail: {$email}\nPhone: {$phone}\n\n— ".$this->site_name(), $this->mail_headers());

        $target = esc_url_raw($_POST['frn_redirect'] ?? wp_get_referer() ?? home_url('/'));
        wp_safe_redirect(add_query_arg('frn', 'ok', $target));
        exit;
    }

    private function redirect_with_error($msg) {
        $url = add_query_arg('frnerr', rawurlencode($msg), wp_get_referer() ?: home_url('/'));
        wp_safe_redirect($url);
        exit;
    }

    public function process_reminders() {
        $tz = wp_timezone();
        $target = (new DateTimeImmutable('today', $tz))->modify('+2 days')->format('Y-m-d');

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE event_date = %s AND emailed_reminder = 0",
            $target
        ));
        if (!$rows) return;

        $admin_email = get_option('admin_email');
        foreach ($rows as $row) {
            $subject = "⏰ Reminder: Your special date is in 2 days ({$row->event_date})";
            $body_user = "Hi {$row->user_name},\n\nYour special date is coming on {$row->event_date}.\n\nNote:\n{$row->note}\n\n— ".$this->site_name();
            $body_admin = "User: {$row->user_name} ({$row->user_email}) has an event on {$row->event_date}.\nPhone: {$row->user_phone}\n\nNote:\n{$row->note}\n\n— ".$this->site_name();

            if (wp_mail($row->user_email, $subject, $body_user, $this->mail_headers()) &&
                wp_mail($admin_email, "[Admin] ".$subject, $body_admin, $this->mail_headers())) {
                $wpdb->update($table, ['emailed_reminder' => 1], ['id' => $row->id]);
            }
        }
    }

    private function mail_headers() {
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        $domain = parse_url(home_url(), PHP_URL_HOST);
        $headers[] = 'From: ' . $this->site_name() . ' <no-reply@' . ltrim($domain, '.') . '>';
        $headers[] = 'Reply-To: ' . get_option('admin_email');
        return $headers;
    }

    private function site_name() {
        return wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);
    }
}

new Flower_Reminder_Notifier();
