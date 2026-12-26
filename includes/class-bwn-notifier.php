<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class BWN_Notifier {
    
    /**
     * Hook the notifier actions.
     */
    public static function init() {
        add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'send_order_notification' ), 10, 2 );
        // Fired by WP-Cron / Action Scheduler when a failed send is retried.
        add_action( 'bwn_retry_notification', array( __CLASS__, 'handle_retry_notification' ), 10, 2 );
    }

    /**
     * Send order details to Bale on order status processing.
     */
    public static function send_order_notification( $order_id, $order = null ) {
        if ( ! $order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order ) {
            return;
        }

        self::dispatch_notification( $order, 0 );
    }

    /**
     * Retry handler scheduled after a failed send.
     *
     * @param int $order_id Order ID.
     * @param int $attempt  Retry number (1 = first retry after the initial attempt).
     */
    public static function handle_retry_notification( $order_id, $attempt = 1 ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        self::dispatch_notification( $order, max( 1, (int) $attempt ) );
    }

    /**
     * Build and send the notification, log the outcome and schedule a retry
     * when the attempt failed and retries are still available.
     *
     * @param WC_Order $order
     * @param int      $attempt 0 for the initial send, 1+ for retries.
     */
    private static function dispatch_notification( WC_Order $order, $attempt = 0 ) {
        $order_id  = $order->get_id();
        $message   = self::build_message( $order );
        $photo_url = self::get_receipt_photo_url( $order );

        if ( $photo_url ) {
            $result = self::send_photo( $photo_url, $message );
            if ( ! $result['success'] ) {
                // Bale couldn't fetch/accept the receipt image (unreachable
                // URL, format, size, ...) — the order details still matter
                // more than the receipt, so fall back to the plain text
                // message instead of silently sending nothing.
                $result = self::send_to_bale( $message );
            }
        } else {
            $result = self::send_to_bale( $message );
        }

        $success = ! empty( $result['success'] );
        self::log_entry( $order_id, $success, $success ? '' : ( $result['error'] ?? '' ), $attempt );

        if ( ! $success ) {
            self::maybe_schedule_retry( $order, $attempt, $result );
        }
    }

    /**
     * Number of retries after a failed send (0 disables retries).
     */
    public static function get_retry_count() {
        return max( 0, (int) BWN_Admin::get_option( 'retry_count', 3 ) );
    }

    /**
     * Minutes between retry attempts.
     */
    public static function get_retry_delay_minutes() {
        return max( 1, (int) BWN_Admin::get_option( 'retry_delay', 1 ) );
    }

    /**
     * Schedule the next retry if the failure is retryable and retries remain.
     *
     * @param WC_Order $order
     * @param int      $attempt Retry number of the attempt that just failed (0 = initial send).
     * @param array    $result  Result returned by send_to_bale()/send_photo().
     */
    private static function maybe_schedule_retry( WC_Order $order, $attempt, $result ) {
        $max_retries = self::get_retry_count();
        if ( $max_retries <= 0 || $attempt >= $max_retries ) {
            return;
        }

        // Configuration errors, bad token, invalid chat, etc. won't fix themselves.
        if ( isset( $result['retryable'] ) && ! $result['retryable'] ) {
            return;
        }

        $next_attempt = (int) $attempt + 1;
        $timestamp    = time() + ( self::get_retry_delay_minutes() * 60 );
        $args         = array( $order->get_id(), $next_attempt );

        // Prefer WooCommerce's Action Scheduler (bundled with WC) when it is
        // available; fall back to WP-Cron on installs where it isn't loaded.
        if ( function_exists( 'as_schedule_single_action' ) ) {
            as_schedule_single_action( $timestamp, 'bwn_retry_notification', $args, 'bwn-notifier' );
        } else {
            wp_schedule_single_event( $timestamp, 'bwn_retry_notification', $args );
        }
    }

    /**
     * The receipt photo only gets sent for orders created via the Payment
     * Link tool (admin-recorded manual/Instagram sale, `_wpl_created_by`
     * meta — see inc/payment-link/includes/class-order-handler.php in the
     * theme) and only if one was actually attached via the existing
     * "ضمیمه سفارش" metabox (`_order_image`, class-order-metabox.php) —
     * that field isn't necessarily a receipt on a normal online order, so
     * it's not treated as one there.
     */
    private static function get_receipt_photo_url( WC_Order $order ): string {
        if ( ! self::is_manual_order( $order ) ) {
            return '';
        }
        $image_id = (int) $order->get_meta( '_order_image' );
        return $image_id ? (string) wp_get_attachment_url( $image_id ) : '';
    }

    /** Whether $order was created by an admin via the Payment Link tool rather than the normal storefront checkout. */
    public static function is_manual_order( WC_Order $order ): bool {
        return (bool) $order->get_meta( '_wpl_created_by' );
    }

    /**
     * Send raw message via Bale Bot API.
     */
    public static function send_to_bale( $text ) {
        $token   = BWN_Admin::get_option( 'bot_token' );
        $chat_id = BWN_Admin::get_option( 'chat_id' );

        if ( empty( $token ) || empty( $chat_id ) ) {
            return array( 'success' => false, 'error' => 'توکن یا Chat ID تنظیم نشده است.', 'retryable' => false );
        }

        $response = wp_remote_post(
            BWN_BALE_API . $token . '/sendMessage',
            array(
                'body'        => wp_json_encode( array(
                    'chat_id'    => $chat_id,
                    'text'       => $text,
                    'parse_mode' => 'HTML',
                ) ),
                'headers'     => array( 'Content-Type' => 'application/json' ),
                'timeout'     => 15,
                'data_format' => 'body',
            )
        );

        if ( is_wp_error( $response ) ) {
            return array( 'success' => false, 'error' => $response->get_error_message(), 'retryable' => true );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $json = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code === 200 && ! empty( $json['ok'] ) ) {
            return array( 'success' => true );
        }

        return array(
            'success'   => false,
            'error'     => $json['description'] ?? "HTTP {$code}",
            'retryable' => self::is_retryable_http_code( $code ),
        );
    }

    /**
     * Whether an HTTP status from the Bale API is worth retrying: rate limits,
     * timeouts and server errors are transient; other 4xx errors (bad token,
     * bad chat, malformed request, ...) are not.
     */
    private static function is_retryable_http_code( $code ) {
        $code = (int) $code;
        return in_array( $code, array( 0, 408, 425, 429 ), true ) || $code >= 500;
    }

    /**
     * Send a photo via Bale Bot API's sendPhoto, by URL — per docs.bale.ai,
     * `photo` accepts a plain HTTP(S) URL (Bale fetches it server-side,
     * ≤5MB) alongside file_id/multipart, so the existing WP attachment URL
     * from _order_image needs no re-upload. No `parse_mode` here (unlike
     * sendMessage) — it isn't a documented sendPhoto parameter.
     */
    public static function send_photo( $photo_url, $caption ) {
        $token   = BWN_Admin::get_option( 'bot_token' );
        $chat_id = BWN_Admin::get_option( 'chat_id' );

        if ( empty( $token ) || empty( $chat_id ) ) {
            return array( 'success' => false, 'error' => 'توکن یا Chat ID تنظیم نشده است.', 'retryable' => false );
        }

        // Bale's documented caption limit is 4096 characters, same as sendMessage's text limit.
        if ( function_exists( 'mb_substr' ) && mb_strlen( $caption ) > 4096 ) {
            $caption = mb_substr( $caption, 0, 4096 );
        }

        $response = wp_remote_post(
            BWN_BALE_API . $token . '/sendPhoto',
            array(
                'body'        => wp_json_encode( array(
                    'chat_id' => $chat_id,
                    'photo'   => $photo_url,
                    'caption' => $caption,
                ) ),
                'headers'     => array( 'Content-Type' => 'application/json' ),
                'timeout'     => 20,
                'data_format' => 'body',
            )
        );

        if ( is_wp_error( $response ) ) {
            return array( 'success' => false, 'error' => $response->get_error_message(), 'retryable' => true );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $json = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code === 200 && ! empty( $json['ok'] ) ) {
            return array( 'success' => true );
        }

        return array(
            'success'   => false,
            'error'     => $json['description'] ?? "HTTP {$code}",
            'retryable' => self::is_retryable_http_code( $code ),
        );
    }

    /**
     * Build message text by parsing placeholders and templates.
     */
    public static function build_message( WC_Order $order ) {
        // Auto-selected per order (not a per-request toggle an admin has to
        // remember) — every call site (real dispatch, the settings page's
        // test button, anything else that calls build_message()) picks the
        // right template for free just by which order gets passed in.
        $is_manual   = self::is_manual_order( $order );
        $option_key  = $is_manual ? 'message_template_manual' : 'message_template';
        $template    = BWN_Admin::get_option( $option_key, '' );

        if ( empty( trim( $template ) ) ) {
            $template = $is_manual ? self::get_default_manual_message_template() : self::get_default_message_template();
        }

        $placeholders = self::get_available_placeholders( $order );

        // Resolve {if ...} conditionals BEFORE placeholders are substituted, so
        // conditions can inspect raw values (e.g. numeric order_total) and
        // branch text may freely contain placeholders of its own.
        $msg = self::process_conditionals( $template, $order, $placeholders );

        // Replace standard placeholders
        foreach ( $placeholders as $key => $data ) {
            $msg = str_replace( '{' . $key . '}', $data['val'], $msg );
        }
        
        // Replace custom meta placeholders: {meta:some_key}
        $msg = preg_replace_callback( '/\{meta:([a-zA-Z0-9_\-\:]+)\}/', function( $matches ) use ( $order ) {
            $meta_key = $matches[1];
            $val = $order->get_meta( $meta_key );
            if ( is_array( $val ) || is_object( $val ) ) {
                return wp_json_encode( $val );
            }
            return (string) $val;
        }, $msg );
        
        // Clean up excessive newlines
        $msg = preg_replace( "/\n{3,}/", "\n\n", $msg );

        return trim( $msg );
    }

    /**
     * Resolve {if ...} conditionals in a template.
     *
     * Supported forms:
     *   {if order_total > 5000000}متن درست{else}متن غلط{/if}
     *   {if order_total > 5000000}متن درست{/if}
     *   {if order_total > 5000000 ? "متن درست" : "متن غلط"}
     *
     * Conditions can combine comparisons with && and ||, e.g.
     *   {if billing_state == "البرز" && order_total >= 1000000}...{/if}
     * Nested block conditionals are resolved inside-out.
     *
     * @param string   $message      Template text.
     * @param WC_Order $order        Order being rendered.
     * @param array    $placeholders Placeholder definitions from get_available_placeholders().
     * @return string
     */
    public static function process_conditionals( $message, $order, $placeholders = array() ) {
        if ( ! is_string( $message ) || false === stripos( $message, '{if' ) ) {
            return $message;
        }

        // Inline ternary form: {if <condition> ? "<true text>" : "<false text>"}
        // A condition may reference variables as {order_total} or order_total.
        $condition = '(?:\{[^{}]*\}|[^{}])+?';
        $ternary_patterns = array(
            '/\{if\s+(' . $condition . ')\s*\?\s*"([^"]*)"\s*:\s*"([^"]*)"\s*\}/is',
            '/\{if\s+(' . $condition . ')\s*\?\s*\'([^\']*)\'\s*:\s*\'([^\']*)\'\s*\}/is',
        );
        foreach ( $ternary_patterns as $pattern ) {
            do {
                $count   = 0;
                $updated = preg_replace_callback(
                    $pattern,
                    function ( $matches ) use ( $order, $placeholders ) {
                        $condition = self::decode_condition( $matches[1] );
                        return self::evaluate_condition( $condition, $order, $placeholders ) ? $matches[2] : $matches[3];
                    },
                    $message,
                    -1,
                    $count
                );
                if ( null === $updated ) {
                    break;
                }
                $message = $updated;
            } while ( $count > 0 );
        }

        // Block form: {if <condition>}<true>{else}<false>{/if}. The body must
        // not contain another opening {if, so the innermost block always
        // matches first and nested blocks resolve one layer per pass.
        $block_pattern = '/\{if\s+(' . $condition . ')\}((?:(?!\{if\s).)*?)\{\/if\}/is';
        for ( $i = 0; $i < 50; $i++ ) {
            $count   = 0;
            $updated = preg_replace_callback(
                $block_pattern,
                function ( $matches ) use ( $order, $placeholders ) {
                    $condition  = self::decode_condition( $matches[1] );
                    $parts      = preg_split( '/\{else\}/i', $matches[2], 2 );
                    $true_part  = $parts[0];
                    $false_part = $parts[1] ?? '';
                    return self::evaluate_condition( $condition, $order, $placeholders ) ? $true_part : $false_part;
                },
                $message,
                -1,
                $count
            );
            if ( null === $updated || 0 === $count ) {
                break;
            }
            $message = $updated;
        }

        return $message;
    }

    /**
     * Condition text may have been HTML-entity-encoded by wp_kses_post on save
     * (e.g. "&gt;" instead of ">").
     */
    private static function decode_condition( $condition ) {
        return trim( html_entity_decode( (string) $condition, ENT_QUOTES, 'UTF-8' ) );
    }

    /**
     * Evaluate a condition that may contain || (OR) and && (AND) groups.
     * && binds tighter than ||; evaluation is left to right.
     */
    private static function evaluate_condition( $condition, $order, $placeholders ) {
        if ( '' === $condition ) {
            return false;
        }

        foreach ( self::split_condition( $condition, '||' ) as $or_group ) {
            $or_group = trim( $or_group );
            if ( '' === $or_group ) {
                continue;
            }

            $and_ok = true;
            foreach ( self::split_condition( $or_group, '&&' ) as $and_group ) {
                if ( ! self::evaluate_comparison( trim( $and_group ), $order, $placeholders ) ) {
                    $and_ok = false;
                    break;
                }
            }
            if ( $and_ok ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split a condition on a delimiter, ignoring delimiters inside quotes.
     */
    private static function split_condition( $condition, $delimiter ) {
        $parts    = array();
        $current  = '';
        $quote    = '';
        $length   = strlen( $condition );
        $delimlen = strlen( $delimiter );

        for ( $i = 0; $i < $length; $i++ ) {
            $char = $condition[ $i ];
            if ( '' !== $quote ) {
                if ( '\\' === $char && $i + 1 < $length ) {
                    $current .= $char . $condition[ $i + 1 ];
                    $i++;
                    continue;
                }
                if ( $char === $quote ) {
                    $quote = '';
                }
                $current .= $char;
                continue;
            }
            if ( '"' === $char || "'" === $char ) {
                $quote   = $char;
                $current .= $char;
                continue;
            }
            if ( substr( $condition, $i, $delimlen ) === $delimiter ) {
                $parts[] = $current;
                $current = '';
                $i      += $delimlen - 1;
                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;

        return $parts;
    }

    /**
     * Evaluate a single comparison (or a bare truthy variable).
     */
    private static function evaluate_comparison( $comparison, $order, $placeholders ) {
        if ( '' === $comparison ) {
            return false;
        }

        if ( ! preg_match( '/^(.+?)\s*(>=|<=|==|!=|=|>|<)\s*(.+)$/su', $comparison, $matches ) ) {
            return self::is_truthy( self::resolve_operand( $comparison, $order, $placeholders, false ) );
        }

        $left  = self::resolve_operand( $matches[1], $order, $placeholders, false );
        $op    = '=' === $matches[2] ? '==' : $matches[2];
        $right = self::resolve_operand( $matches[3], $order, $placeholders );

        // Compare numerically when at least one side is a real number
        // (numeric variable or numeric literal) and the other side is numeric.
        $left_is_num  = is_int( $left ) || is_float( $left );
        $right_is_num = is_int( $right ) || is_float( $right );
        $left_num     = self::coerce_number( $left );
        $right_num    = self::coerce_number( $right );
        $numeric      = null !== $left_num && null !== $right_num
            && ( $left_is_num || $right_is_num );

        if ( $numeric ) {
            $a = $left_num;
            $b = $right_num;
        } else {
            $a = trim( self::stringify( $left ) );
            $b = trim( self::stringify( $right ) );
        }

        switch ( $op ) {
            case '>':
                return $numeric ? $a > $b : strcmp( $a, $b ) > 0;
            case '>=':
                return $numeric ? $a >= $b : strcmp( $a, $b ) >= 0;
            case '<':
                return $numeric ? $a < $b : strcmp( $a, $b ) < 0;
            case '<=':
                return $numeric ? $a <= $b : strcmp( $a, $b ) <= 0;
            case '!=':
                return $numeric ? $a != $b : $a !== $b;
            case '==':
            default:
                return $numeric ? $a == $b : $a === $b;
        }
    }

    /**
     * Resolve one operand of a comparison: quoted string, variable
     * (placeholder key, numeric order field or meta:key) or literal.
     * Unquoted tokens that are not known variables are treated as strings
     * when $allow_literal is true (right-hand side) and as an empty/unknown
     * variable when false (left-hand side).
     */
    private static function resolve_operand( $token, $order, $placeholders, $allow_literal = true ) {
        $token = trim( (string) $token );
        $len   = strlen( $token );

        if ( $len >= 2 ) {
            $first = $token[0];
            $last  = $token[ $len - 1 ];
            if ( ( '"' === $first && '"' === $last ) || ( "'" === $first && "'" === $last ) ) {
                $inner = substr( $token, 1, -1 );
                return str_replace( array( '\\"', "\\'", '\\\\' ), array( '"', "'", '\\' ), $inner );
            }
        }

        $name = $token;
        if ( $len >= 2 && '{' === $name[0] && '}' === $name[ $len - 1 ] ) {
            $name = substr( $name, 1, -1 );
        }
        $name = ltrim( $name, '$' );

        if ( self::is_condition_variable( $name, $placeholders ) ) {
            return self::get_condition_value( $name, $order, $placeholders );
        }

        $number = self::parse_numeric_literal( $token );
        if ( null !== $number ) {
            return $number;
        }

        return $allow_literal ? $token : '';
    }

    private static function is_condition_variable( $name, $placeholders ) {
        if ( '' === $name ) {
            return false;
        }
        if ( 0 === strpos( $name, 'meta:' ) ) {
            return true;
        }
        if ( in_array( $name, array( 'order_total', 'order_subtotal', 'order_shipping' ), true ) ) {
            return true;
        }
        return is_array( $placeholders ) && isset( $placeholders[ $name ] );
    }

    /**
     * Value of a variable inside a condition. Monetary order fields are
     * returned as raw numbers (no thousand separators) so comparisons are
     * numeric; everything else uses the same value as its placeholder.
     */
    private static function get_condition_value( $name, $order, $placeholders ) {
        if ( 0 === strpos( $name, 'meta:' ) ) {
            if ( ! $order ) {
                return '';
            }
            $meta_key = substr( $name, strlen( 'meta:' ) );
            $value    = $order->get_meta( $meta_key );
            if ( is_array( $value ) || is_object( $value ) ) {
                return wp_json_encode( $value );
            }
            return is_scalar( $value ) ? (string) $value : '';
        }

        if ( $order ) {
            switch ( $name ) {
                case 'order_total':
                    return (float) $order->get_total();
                case 'order_subtotal':
                    return (float) $order->get_subtotal();
                case 'order_shipping':
                    return (float) $order->get_shipping_total();
            }
        }

        if ( is_array( $placeholders ) && isset( $placeholders[ $name ]['val'] ) ) {
            return (string) $placeholders[ $name ]['val'];
        }

        return '';
    }

    /**
     * Parse a numeric literal, tolerating thousands separators and Persian /
     * Arabic digits. Returns null when the token is not a number.
     */
    private static function parse_numeric_literal( $value ) {
        if ( ! is_string( $value ) ) {
            return is_int( $value ) || is_float( $value ) ? (float) $value : null;
        }

        $value = trim( $value );
        if ( '' === $value ) {
            return null;
        }

        $value = strtr( $value, array(
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', ',' => '', '٬' => '', ' ' => '', ' ' => '',
        ) );

        if ( ! preg_match( '/^[+-]?(\d+(\.\d+)?|\.\d+)$/', $value ) ) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Convert a numeric value or numeric string to float; null otherwise.
     */
    private static function coerce_number( $value ) {
        if ( is_int( $value ) || is_float( $value ) ) {
            return (float) $value;
        }
        return self::parse_numeric_literal( $value );
    }

    private static function stringify( $value ) {
        if ( is_bool( $value ) ) {
            return $value ? 'true' : 'false';
        }
        if ( is_array( $value ) || is_object( $value ) ) {
            return wp_json_encode( $value );
        }
        return (string) $value;
    }

    private static function is_truthy( $value ) {
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return 0.0 != $value;
        }
        $value = strtolower( trim( self::stringify( $value ) ) );
        return ! in_array( $value, array( '', '0', 'false', 'no', 'خیر' ), true );
    }

    /**
     * Get default notification template.
     */
    public static function get_default_message_template() {
        return "{order_items}

منبع سفارش : {order_source}

روش ارسال : {shipping_method}

مجموع سبد خرید : {order_subtotal} {currency_symbol}
هزینه ارسال : {order_shipping} {currency_symbol}

مجموع : {order_total} {currency_symbol}
{order_date}

{customer_name}
{billing_state}
{billing_city}
{billing_address}
{billing_postcode}

آدرس ایمیل:
{customer_email}

تلفن:
{customer_phone}

توضیحات :
{customer_note}

شماره سفارش : {order_id}

لینک محصولات :

{product_links}";
    }

    /**
     * Default template for orders created by an admin via the Payment Link
     * tool (a real sale that happened elsewhere — e.g. Instagram — recorded
     * on the site afterward, not paid through the online gateway). Freely
     * editable from the settings screen same as the normal template; this
     * is just a sensible starting point.
     */
    public static function get_default_manual_message_template() {
        return "📌 فاکتور دستی (ثبت‌شده توسط ادمین)

{order_items}

مجموع سبد خرید : {order_subtotal} {currency_symbol}
هزینه ارسال : {order_shipping} {currency_symbol}

مجموع : {order_total} {currency_symbol}
{order_date}

{customer_name}
{billing_state}
{billing_city}
{billing_address}
{billing_postcode}

تلفن:
{customer_phone}

شماره سفارش : {order_id}

رسید پرداخت : {receipt_url}";
    }

    /**
     * Map order values to standard placeholders.
     */
    public static function get_available_placeholders( $order ) {
        $placeholders = array(
            'order_id'        => array( 'label' => 'شناسه سفارش', 'val' => '' ),
            'order_number'    => array( 'label' => 'شماره سفارش', 'val' => '' ),
            'order_status'    => array( 'label' => 'وضعیت سفارش', 'val' => '' ),
            'order_date'      => array( 'label' => 'تاریخ سفارش (شمسی)', 'val' => '' ),
            'currency_symbol' => array( 'label' => 'نماد ارز', 'val' => '' ),
            'order_items'     => array( 'label' => 'اقلام سفارش', 'val' => '' ),
            'product_links'   => array( 'label' => 'لینک محصولات', 'val' => '' ),
            'order_source'    => array( 'label' => 'منبع سفارش', 'val' => '' ),
            'shipping_method' => array( 'label' => 'روش ارسال', 'val' => '' ),
            'order_subtotal'  => array( 'label' => 'مجموع سبد خرید', 'val' => '' ),
            'order_shipping'  => array( 'label' => 'هزینه ارسال', 'val' => '' ),
            'order_total'     => array( 'label' => 'مجموع نهایی', 'val' => '' ),
            'customer_name'   => array( 'label' => 'نام خریدار', 'val' => '' ),
            'customer_phone'  => array( 'label' => 'تلفن خریدار', 'val' => '' ),
            'customer_email'  => array( 'label' => 'ایمیل خریدار', 'val' => '' ),
            'billing_state'   => array( 'label' => 'استان خریدار', 'val' => '' ),
            'billing_city'    => array( 'label' => 'شهر خریدار', 'val' => '' ),
            'billing_address' => array( 'label' => 'آدرس خریدار', 'val' => '' ),
            'billing_postcode'=> array( 'label' => 'کد پستی خریدار', 'val' => '' ),
            'customer_note'   => array( 'label' => 'توضیحات سفارش', 'val' => '' ),

            'is_manual_order' => array( 'label' => 'ثبت‌شده توسط ادمین؟ (بله/خیر)', 'val' => '' ),
            'receipt_url'     => array( 'label' => 'لینک تصویر رسید (ضمیمه سفارش)', 'val' => '' ),

            'payment_method'       => array( 'label' => 'شناسه درگاه پرداخت', 'val' => '' ),
            'payment_method_title' => array( 'label' => 'نام درگاه پرداخت', 'val' => '' ),
            'payment_transaction_id' => array( 'label' => 'کد رهگیری / هش تراکنش', 'val' => '' ),
        );

        $placeholders = array_merge( $placeholders, self::get_attribution_placeholder_defs() );

        if ( $order ) {
            $currency = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
            
            $placeholders['order_id']['val']        = $order->get_id();
            $placeholders['order_number']['val']    = $order->get_order_number();
            $placeholders['order_status']['val']    = $order->get_status();
            $placeholders['order_date']['val']      = BWN_Jalali::order_date( $order );
            $placeholders['currency_symbol']['val'] = $currency;
            
            $items_text = '';
            $links_text = '';
            foreach ( $order->get_items() as $item ) {
                $product  = $item->get_product();
                $name     = $item->get_name();
                $qty      = $item->get_quantity();
                $price    = number_format( (float) $order->get_item_subtotal( $item, false, true ) );
                $url      = $product ? get_permalink( $product->get_id() ) : '';

                $variation = self::get_item_variation_text( $item );
                if ( '' !== $variation ) {
                    $name = self::get_item_base_name( $item ) . "\n" . $variation;
                }

                $items_text .= "{$name}\n{$price} {$currency} × {$qty}\n\n";
                if ( $url ) $links_text .= "{$name}\n{$url}\n\n";
            }
            $placeholders['order_items']['val']   = trim( $items_text );
            $placeholders['product_links']['val'] = trim( $links_text );
            
            $placeholders['order_source']['val']    = self::get_order_source( $order );
            $placeholders['shipping_method']['val'] = self::get_shipping_method( $order );
            $placeholders['order_subtotal']['val']  = number_format( (float) $order->get_subtotal() );
            $placeholders['order_shipping']['val']  = number_format( (float) $order->get_shipping_total() );
            $placeholders['order_total']['val']     = number_format( (float) $order->get_total() );
            
            $placeholders['customer_name']['val']   = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            $placeholders['customer_phone']['val']  = $order->get_billing_phone();
            $placeholders['customer_email']['val']  = $order->get_billing_email();
            $placeholders['billing_state']['val']   = $order->get_billing_state();
            $placeholders['billing_city']['val']    = $order->get_billing_city();
            $placeholders['billing_address']['val'] = trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() );
            $placeholders['billing_postcode']['val']= $order->get_billing_postcode();
            $placeholders['customer_note']['val']   = $order->get_customer_note();

            $placeholders['is_manual_order']['val'] = self::is_manual_order( $order ) ? 'بله' : 'خیر';
            $placeholders['receipt_url']['val']     = self::get_receipt_photo_url( $order );

            $placeholders['payment_method']['val']         = $order->get_payment_method();
            $placeholders['payment_method_title']['val']   = $order->get_payment_method_title();
            $placeholders['payment_transaction_id']['val'] = $order->get_transaction_id();

            foreach ( self::get_attribution_placeholder_defs() as $key => $data ) {
                $field = substr( $key, strlen( 'attribution_' ) );
                $placeholders[ $key ]['val'] = (string) $order->get_meta( '_wc_order_attribution_' . $field );
            }
        } else {
            foreach ( $placeholders as $k => $v ) {
                $placeholders[$k]['val'] = '(نمونه تستی)';
            }
        }

        return $placeholders;
    }

    /**
     * Product name without the "- attr1, attr2" suffix WooCommerce appends to variation names.
     */
    private static function get_item_base_name( $item ) {
        $parent = wc_get_product( $item->get_product_id() );
        return $parent ? $parent->get_name() : $item->get_name();
    }

    /**
     * Selected variation attributes of a line item, e.g. "رنگ : قرمز ، پایه : 9005".
     * Returns '' for non-variable items.
     */
    private static function get_item_variation_text( $item ) {
        if ( ! $item->get_variation_id() ) {
            return '';
        }

        // $include_all: by default WooCommerce hides attribute values that already appear in the item name ("… - H4").
        $parts = array();
        foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
            $key   = trim( wp_strip_all_tags( $meta->display_key ) );
            $value = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $meta->display_value ) ) );
            if ( '' !== $key && '' !== $value ) {
                $parts[] = "{$key} : {$value}";
            }
        }

        return implode( ' ، ', $parts );
    }

    /**
     * Definitions for WooCommerce Order Attribution placeholders.
     * Mirrors the field list tracked by WooCommerce core (meta prefix `_wc_order_attribution_`).
     */
    public static function get_attribution_placeholder_defs() {
        $fields = array(
            'source_type'          => 'نوع منبع (attribution)',
            'referrer'             => 'ارجاع‌دهنده (Referrer)',
            'utm_campaign'         => 'کمپین (utm_campaign)',
            'utm_source'           => 'منبع (utm_source)',
            'utm_medium'           => 'رسانه (utm_medium)',
            'utm_content'          => 'محتوا (utm_content)',
            'utm_id'               => 'شناسه UTM (utm_id)',
            'utm_term'             => 'عبارت جستجو (utm_term)',
            'utm_source_platform'  => 'پلتفرم منبع (utm_source_platform)',
            'utm_creative_format'  => 'فرمت تبلیغ (utm_creative_format)',
            'utm_marketing_tactic' => 'تاکتیک بازاریابی (utm_marketing_tactic)',
            'session_entry'        => 'صفحه ورود (session_entry)',
            'session_start_time'   => 'زمان شروع نشست',
            'session_pages'        => 'تعداد صفحات بازدید شده',
            'session_count'        => 'تعداد نشست‌ها',
            'user_agent'           => 'یوزر ایجنت مرورگر',
        );

        $placeholders = array();
        foreach ( $fields as $field => $label ) {
            $placeholders[ 'attribution_' . $field ] = array( 'label' => $label, 'val' => '' );
        }
        return $placeholders;
    }

    /**
     * Fetch order metadata key-value pairs.
     */
    public static function get_order_meta_variables( $order ) {
        $meta_vars = array();
        if ( ! $order ) {
            return $meta_vars;
        }
        
        foreach ( $order->get_meta_data() as $meta ) {
            $key = $meta->key;
            $val = $meta->value;
            
            if ( is_array( $val ) || is_object( $val ) ) {
                $val_str = wp_json_encode( $val );
            } else {
                $val_str = (string) $val;
            }
            
            if ( strlen( $val_str ) > 1000 ) {
                $val_str = substr( $val_str, 0, 1000 ) . '...';
            }
            
            $meta_vars[ $key ] = $val_str;
        }
        
        return $meta_vars;
    }

    /**
     * Get order conversion attribution source.
     */
    public static function get_order_source( WC_Order $order ) {
        return $order->get_meta( '_wc_order_attribution_source_type' )
            ?: $order->get_meta( '_order_source' )
            ?: $order->get_meta( '_utm_source' )
            ?: 'مستقیم';
    }

    /**
     * Resolve user-friendly shipping method names.
     */
    public static function get_shipping_method( WC_Order $order ) {
        $methods = $order->get_shipping_methods();
        if ( empty( $methods ) ) return 'نامشخص';

        $method  = reset( $methods );
        $rate_id = $method->get_meta( 'rate_id' ) ?: $method->get_method_id();

        $map = array(
            'post_shipping'          => 'ارسال پستی',
            'custom_choice_shipping' => 'تیپاکس (پس کرایه)',
            'local_pickup_shipping'  => 'تحویل حضوری',
            'taxi_khatti_shipping'   => 'تاکسی خطی (لنگرود - رشت)',
        );

        return $map[ $rate_id ] ?? ( $method->get_name() ?: $method->get_method_title() ?: 'نامشخص' );
    }

    /**
     * Store execution log inside database.
     */
    public static function log_entry( $order_id, $success, $error = '', $attempt = 0 ) {
        $log   = self::get_log();
        $log[] = array(
            // Not wp_date() — filterable, same reasoning as
            // BWN_Jalali::timestamp_to_jalali(). This is an internal
            // machine log; it should stay a plain, unambiguous Gregorian
            // timestamp regardless of any admin-side Jalali display filter.
            'time'     => ( new DateTime( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' ),
            'order_id' => $order_id,
            'success'  => $success,
            'error'    => $error,
            'attempt'  => (int) $attempt,
        );
        if ( count( $log ) > 20 ) {
            $log = array_slice( $log, -20 );
        }
        update_option( 'bwn_log', $log, false );
    }

    /**
     * Get history log.
     */
    public static function get_log() {
        return get_option( 'bwn_log', array() );
    }
}
