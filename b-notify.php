<?php
/**
 * Plugin Name:       B-Notify for Zalo
 * Description:       Gửi thông báo về nhóm/tài khoản Zalo qua Zalo Bot khi khách gửi form (Contact Form 7, WPForms, Elementor Pro, Gravity Forms, Fluent Forms), đặt hàng WooCommerce hoặc đặt phòng MotoPress Hotel Booking.
 * Version:           1.0.0
 * Author:            Tuấn Bảo
 * Author URI:        https://seodongnai.com
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       b-notify-for-zalo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BNotify_Plugin {

	const OPT      = 'bnotify_settings';
	const LOG_OPT  = 'bnotify_log';
	const CRON     = 'bnotify_send_event';
	const MAX_TEXT = 2000; // Giới hạn ký tự của sendMessage.
	const API_BASE = 'https://bot-api.zaloplatforms.com';
	const MPHB_CHECK = 'bnotify_mphb_check';
	const MPHB_STATUSES = array(
		'pending'         => 'Chờ xử lý',
		'pending-user'    => 'Chờ khách xác nhận',
		'pending-payment' => 'Chờ thanh toán',
		'confirmed'       => 'Đã xác nhận',
		'cancelled'       => 'Đã huỷ',
		'abandoned'       => 'Bị bỏ dở',
	);

	private static $instance;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_bnotify_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_bnotify_get_chats', array( $this, 'handle_get_chats' ) );
		add_action( 'admin_post_bnotify_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( self::CRON, array( $this, 'cron_send' ), 10, 1 );

		// Các plugin form phổ biến.
		add_action( 'wpcf7_mail_sent', array( $this, 'on_cf7' ) );
		add_action( 'wpforms_process_complete', array( $this, 'on_wpforms' ), 10, 4 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'on_elementor' ), 10, 2 );
		add_action( 'gform_after_submission', array( $this, 'on_gravity' ), 10, 2 );
		add_action( 'fluentform/submission_inserted', array( $this, 'on_fluent' ), 10, 3 );

		// Hook mở cho form tự viết: do_action( 'bnotify_notify', 'Tên form', array( 'Họ tên' => '...', ... ) );
		add_action( 'bnotify_notify', array( $this, 'notify' ), 10, 2 );

		// WooCommerce: checkout cổ điển + checkout dạng block, và đổi trạng thái đơn.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_woo_new' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_woo_new' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_woo_status' ), 20, 4 );

		// MotoPress Hotel Booking: hook riêng của plugin + hook gốc WordPress làm dự phòng.
		add_action( 'mphb_create_booking_by_user', array( $this, 'on_mphb_created' ), 20, 1 );
		add_action( 'transition_post_status', array( $this, 'on_mphb_transition' ), 20, 3 );
		add_action( self::MPHB_CHECK, array( $this, 'mphb_check_new' ), 10, 1 );
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'token'    => '',
			'chat_ids' => '',
			'template' => "🔔 Liên hệ mới: {form_name}\n\n{fields}\n\n🌐 {page_url}\n🕒 {time}",
			'async'    => 1,
			'sources'  => array( 'cf7', 'wpforms', 'elementor', 'gravity', 'fluent' ),
			// 'new' = khi vừa tạo; các giá trị khác = khi chuyển sang trạng thái đó.
			'woo_events'    => array( 'new', 'cancelled' ),
			'woo_template'  => "🛒 {event} #{order_id}\n\n👤 {customer}\n📞 {phone}\n📧 {email}\n📍 {address}\n\n{items}\n\n🚚 {shipping}\n💰 Tổng: {total} ({payment})\n📝 {note}\n\n🔗 {admin_url}",
			'mphb_events'   => array( 'new', 'confirmed', 'cancelled' ),
			'mphb_template' => "🏨 {event} #{booking_id}\n\n👤 {customer}\n📞 {phone}\n📧 {email}\n\n📅 {check_in} → {check_out} ({nights} đêm)\n{rooms}\n\n💰 Tổng: {total}\n📌 Trạng thái: {status}\n📝 {note}\n\n🔗 {admin_url}",
		);
	}

	public static function settings() {
		$saved = get_option( self::OPT, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$s     = wp_parse_args( $saved, self::defaults() );
		// Chưa từng lưu công tắc (cài mới / nâng cấp từ bản cũ): tự bật nếu site có plugin đó.
		if ( ! array_key_exists( 'woo_enabled', $saved ) ) {
			$s['woo_enabled'] = class_exists( 'WooCommerce' ) ? 1 : 0;
		}
		if ( ! array_key_exists( 'mphb_enabled', $saved ) ) {
			$s['mphb_enabled'] = function_exists( 'MPHB' ) ? 1 : 0;
		}
		return $s;
	}

	private function token() {
		// Cho phép khai báo token trong wp-config.php để không lưu trong DB.
		if ( defined( 'BNOTIFY_BOT_TOKEN' ) && BNOTIFY_BOT_TOKEN ) {
			return BNOTIFY_BOT_TOKEN;
		}
		return self::settings()['token'];
	}

	public function register_settings() {
		register_setting(
			'b-notify',
			self::OPT,
			array( 'sanitize_callback' => array( $this, 'sanitize' ) )
		);
	}

	public function sanitize( $in ) {
		$d   = self::defaults();
		$old = self::settings();
		$out = array();

		$token = trim( (string) ( $in['token'] ?? '' ) );
		// Ô token để trống = giữ token cũ (không hiển thị lại token trên form).
		$out['token'] = '' === $token ? $old['token'] : sanitize_text_field( $token );

		$ids = preg_split( '/[\s,]+/', (string) ( $in['chat_ids'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		$out['chat_ids'] = implode( "\n", array_map( 'sanitize_text_field', $ids ) );

		$out['template'] = sanitize_textarea_field( $in['template'] ?? $d['template'] );
		$out['async']    = empty( $in['async'] ) ? 0 : 1;
		$out['sources']  = array_values( array_intersect( (array) ( $in['sources'] ?? array() ), $d['sources'] ) );

		$out['woo_enabled']   = empty( $in['woo_enabled'] ) ? 0 : 1;
		$out['mphb_enabled']  = empty( $in['mphb_enabled'] ) ? 0 : 1;
		$out['woo_events']    = array_values( array_map( 'sanitize_key', (array) ( $in['woo_events'] ?? array() ) ) );
		$out['woo_template']  = sanitize_textarea_field( $in['woo_template'] ?? $d['woo_template'] );
		$out['mphb_events']   = array_values( array_intersect( (array) ( $in['mphb_events'] ?? array() ), array_merge( array( 'new' ), array_keys( self::MPHB_STATUSES ) ) ) );
		$out['mphb_template'] = sanitize_textarea_field( $in['mphb_template'] ?? $d['mphb_template'] );

		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Zalo Bot API
	 * ------------------------------------------------------------------ */

	private function api( $method, $params = array(), $http_timeout = 15 ) {
		$token = $this->token();
		if ( ! $token ) {
			return new WP_Error( 'bnotify_no_token', 'Chưa cấu hình Bot Token.' );
		}
		$url  = self::API_BASE . '/bot' . $token . '/' . $method;
		$resp = wp_remote_post(
			$url,
			array(
				'timeout' => $http_timeout,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( (object) $params ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'bnotify_bad_response', 'HTTP ' . wp_remote_retrieve_response_code( $resp ) . ': phản hồi không hợp lệ.' );
		}
		if ( empty( $body['ok'] ) ) {
			$msg = $body['description'] ?? 'Lỗi không xác định';
			$code = $body['error_code'] ?? wp_remote_retrieve_response_code( $resp );
			return new WP_Error( 'bnotify_api_error', $code . ': ' . $msg );
		}
		return $body['result'] ?? true;
	}

	private function chat_ids() {
		return preg_split( '/[\s,]+/', self::settings()['chat_ids'], -1, PREG_SPLIT_NO_EMPTY );
	}

	/** Gửi 1 đoạn text tới tất cả chat_id đã cấu hình. */
	public function send_text( $text ) {
		$text   = $this->truncate( $text );
		$errors = array();
		foreach ( $this->chat_ids() as $chat_id ) {
			$r = $this->api( 'sendMessage', array( 'chat_id' => $chat_id, 'text' => $text ) );
			if ( is_wp_error( $r ) ) {
				// Thử lại 1 lần nếu lỗi mạng / tạm thời.
				sleep( 1 );
				$r = $this->api( 'sendMessage', array( 'chat_id' => $chat_id, 'text' => $text ) );
			}
			if ( is_wp_error( $r ) ) {
				$errors[] = $chat_id . ' → ' . $r->get_error_message();
			}
		}
		if ( ! $this->chat_ids() ) {
			$errors[] = 'Chưa cấu hình chat_id.';
		}
		$this->log( $errors ? 'error' : 'ok', $errors ? implode( '; ', $errors ) : 'Đã gửi tới ' . count( $this->chat_ids() ) . ' chat.' );
		return $errors ? new WP_Error( 'bnotify_send_failed', implode( '; ', $errors ) ) : true;
	}

	private function truncate( $text ) {
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::MAX_TEXT ) {
			return mb_substr( $text, 0, self::MAX_TEXT - 1 ) . '…';
		}
		return $text;
	}

	/* ------------------------------------------------------------------ *
	 * Build & dispatch
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $form_name
	 * @param array  $fields    label => value
	 */
	public function notify( $form_name, $fields ) {
		$lines = array();
		foreach ( (array) $fields as $label => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( 'strval', $value ) ) );
			}
			$value = trim( wp_strip_all_tags( (string) $value ) );
			if ( '' === $value ) {
				continue;
			}
			$lines[] = '▪️ ' . $label . ': ' . $value;
		}

		$page = wp_get_referer();
		$text = $this->render(
			self::settings()['template'],
			array(
				'form_name' => $form_name,
				'fields'    => implode( "\n", $lines ),
				'page_url'  => $page ? $page : home_url( '/' ),
				'ip'        => $this->client_ip(),
			)
		);

		$this->dispatch( apply_filters( 'bnotify_message', $text, $form_name, $fields ) );
	}

	/**
	 * Thay biến {xxx} trong mẫu. Dòng nào chứa biến rỗng sẽ bị bỏ đi
	 * (vd. khách không ghi chú thì không hiện dòng "📝 ").
	 */
	private function render( $template, $vars ) {
		$vars += array(
			'site_name' => get_bloginfo( 'name' ),
			'time'      => wp_date( 'H:i d/m/Y' ),
		);
		$out = array();
		foreach ( preg_split( "/\r\n|\n|\r/", (string) $template ) as $line ) {
			$empty = false;
			$line  = preg_replace_callback(
				'/\{([a-z_]+)\}/',
				function ( $m ) use ( $vars, &$empty ) {
					if ( ! array_key_exists( $m[1], $vars ) ) {
						return $m[0];
					}
					$v = trim( (string) $vars[ $m[1] ] );
					if ( '' === $v ) {
						$empty = true;
					}
					return $v;
				},
				$line
			);
			if ( ! $empty ) {
				$out[] = $line;
			}
		}
		// Gộp nhiều dòng trống liên tiếp.
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) ) );
	}

	/** Gửi ngay hoặc đẩy sang WP-Cron tuỳ cài đặt. */
	private function dispatch( $text ) {
		if ( ! $text ) {
			return;
		}
		if ( self::settings()['async'] ) {
			// Không làm chậm việc gửi form: đẩy sang WP-Cron và kích hoạt ngay.
			wp_schedule_single_event( time(), self::CRON, array( $text ) );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		} else {
			$this->send_text( $text );
		}
	}

	public function cron_send( $text ) {
		$this->send_text( $text );
	}

	private function enabled( $source ) {
		return in_array( $source, (array) self::settings()['sources'], true );
	}

	private function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/* ------------------------------------------------------------------ *
	 * Form integrations
	 * ------------------------------------------------------------------ */

	public function on_cf7( $form ) {
		if ( ! $this->enabled( 'cf7' ) || ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$sub = WPCF7_Submission::get_instance();
		if ( ! $sub ) {
			return;
		}
		$fields = array();
		foreach ( $sub->get_posted_data() as $key => $val ) {
			if ( 0 === strpos( $key, '_' ) ) {
				continue;
			}
			$fields[ $this->humanize( $key ) ] = $val;
		}
		$this->notify( $form->title(), $fields );
	}

	public function on_wpforms( $fields, $entry, $form_data, $entry_id ) {
		if ( ! $this->enabled( 'wpforms' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $fields as $f ) {
			$out[ $f['name'] ?? ( 'Field ' . ( $f['id'] ?? '' ) ) ] = $f['value'] ?? '';
		}
		$this->notify( $form_data['settings']['form_title'] ?? 'WPForms', $out );
	}

	public function on_elementor( $record, $handler ) {
		if ( ! $this->enabled( 'elementor' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $f ) {
			$out[ ! empty( $f['title'] ) ? $f['title'] : $this->humanize( $id ) ] = $f['value'] ?? '';
		}
		$this->notify( $record->get_form_settings( 'form_name' ) ?: 'Elementor Form', $out );
	}

	public function on_gravity( $entry, $form ) {
		if ( ! $this->enabled( 'gravity' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $form['fields'] as $field ) {
			if ( ! empty( $field->inputs ) && is_array( $field->inputs ) ) {
				$parts = array();
				foreach ( $field->inputs as $input ) {
					$parts[] = rgar( $entry, (string) $input['id'] );
				}
				$value = implode( ' ', array_filter( $parts ) );
			} else {
				$value = rgar( $entry, (string) $field->id );
			}
			$out[ $field->label ] = $value;
		}
		$this->notify( $form['title'] ?? 'Gravity Form', $out );
	}

	public function on_fluent( $entry_id, $form_data, $form ) {
		if ( ! $this->enabled( 'fluent' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $form_data as $key => $val ) {
			if ( 0 === strpos( $key, '_' ) || in_array( $key, array( '__fluent_form_embded_post_id' ), true ) ) {
				continue;
			}
			if ( is_array( $val ) && isset( $val['first_name'] ) ) {
				$val = trim( ( $val['first_name'] ?? '' ) . ' ' . ( $val['last_name'] ?? '' ) );
			}
			$out[ $this->humanize( $key ) ] = $val;
		}
		$this->notify( $form->title ?? 'Fluent Form', $out );
	}

	private function humanize( $key ) {
		$map = apply_filters(
			'bnotify_field_labels',
			array(
				'your-name'    => 'Họ tên',
				'your-email'   => 'Email',
				'your-phone'   => 'Điện thoại',
				'your-subject' => 'Tiêu đề',
				'your-message' => 'Nội dung',
				'names'        => 'Họ tên',
				'email'        => 'Email',
				'phone'        => 'Điện thoại',
				'message'      => 'Nội dung',
			)
		);
		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}
		return ucfirst( str_replace( array( '-', '_' ), ' ', $key ) );
	}

	/* ------------------------------------------------------------------ *
	 * WooCommerce
	 * ------------------------------------------------------------------ */

	/** @param string $key 'woo_events' | 'mphb_events' */
	private function event_on( $key, $event ) {
		$s      = self::settings();
		$prefix = substr( $key, 0, -7 ); // bỏ '_events'.
		if ( empty( $s[ $prefix . '_enabled' ] ) ) {
			return false;
		}
		return in_array( $event, (array) $s[ $key ], true );
	}

	/** Chuyển chuỗi giá HTML của WooCommerce/MotoPress thành chữ thuần. */
	private function plain( $html ) {
		$text = str_ireplace( array( '<br/>', '<br />', '<br>' ), ', ', (string) $html );
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
	}

	/** @param int|WC_Order $order_or_id */
	public function on_woo_new( $order_or_id ) {
		if ( ! $this->event_on( 'woo_events', 'new' ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = is_object( $order_or_id ) ? $order_or_id : wc_get_order( $order_or_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || $order->get_meta( '_bnotify_notified' ) ) {
			return;
		}
		// Đánh dấu để không gửi trùng (2 hook checkout có thể cùng chạy).
		$order->update_meta_data( '_bnotify_notified', time() );
		$order->save_meta_data();

		$this->dispatch( $this->woo_message( $order, 'Đơn hàng mới' ) );
	}

	public function on_woo_status( $order_id, $from, $to, $order = null ) {
		if ( ! $this->event_on( 'woo_events', $to ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$label = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $to ) : $to;
		$this->dispatch( $this->woo_message( $order, 'Đơn hàng chuyển sang “' . $label . '”' ) );
	}

	/**
	 * Địa chỉ giao hàng (hoặc thanh toán nếu không có) KHÔNG kèm tên khách / công ty,
	 * vì tên đã có ở biến {customer}. Chỉ đọc dữ liệu đơn, không đụng code WooCommerce.
	 */
	private function woo_address( $order ) {
		foreach ( array( 'shipping', 'billing' ) as $type ) {
			$fields = $order->get_address( $type );
			if ( empty( $fields['address_1'] ) && empty( $fields['city'] ) ) {
				continue;
			}
			unset( $fields['first_name'], $fields['last_name'], $fields['company'], $fields['email'], $fields['phone'] );

			if ( function_exists( 'WC' ) && WC()->countries ) {
				return WC()->countries->get_formatted_address( $fields, ', ' );
			}
			return implode( ', ', array_filter( array( $fields['address_1'] ?? '', $fields['address_2'] ?? '', $fields['city'] ?? '', $fields['state'] ?? '' ) ) );
		}
		return '';
	}

	private function woo_message( $order, $event ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = '• ' . $item->get_name() . ' × ' . $item->get_quantity() . ' = ' . $this->plain( $order->get_formatted_line_subtotal( $item ) );
		}

		$address = $this->woo_address( $order );

		$vars = array(
			'event'     => $event,
			'order_id'  => $order->get_order_number(),
			'status'    => function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status(),
			'customer'  => $order->get_formatted_billing_full_name(),
			'phone'     => $order->get_billing_phone(),
			'email'     => $order->get_billing_email(),
			'address'   => $this->plain( $address ),
			'items'     => implode( "\n", $items ),
			'shipping'  => $order->get_shipping_method(),
			'total'     => $this->plain( $order->get_formatted_order_total() ),
			'payment'   => $order->get_payment_method_title(),
			'note'      => $order->get_customer_note(),
			'admin_url' => $order->get_edit_order_url(),
		);

		return apply_filters( 'bnotify_woo_message', $this->render( self::settings()['woo_template'], $vars ), $order, $event );
	}

	/* ------------------------------------------------------------------ *
	 * MotoPress Hotel Booking
	 * ------------------------------------------------------------------ */

	/** Gọi method nếu tồn tại, tránh lỗi khi MotoPress đổi API giữa các phiên bản. */
	private function call( $obj, $method, $default = '' ) {
		return ( is_object( $obj ) && method_exists( $obj, $method ) ) ? $obj->$method() : $default;
	}

	/** Đặt phòng vừa tạo từ trang thanh toán (hook của MotoPress). */
	public function on_mphb_created( $booking ) {
		$id = (int) $this->call( $booking, 'getId', 0 );
		if ( $id ) {
			$this->mphb_send_new( $id );
		}
	}

	/**
	 * Hook gốc WordPress: bắt đổi trạng thái, và làm dự phòng cho đặt phòng mới
	 * (vd. đặt phòng do admin tạo, hoặc nếu hook của MotoPress không chạy).
	 */
	public function on_mphb_transition( $new_status, $old_status, $post ) {
		if ( ! $post || 'mphb_booking' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		if ( in_array( $new_status, array( 'auto-draft', 'draft', 'trash', 'inherit' ), true ) ) {
			return;
		}

		if ( in_array( $old_status, array( 'new', 'auto-draft', 'draft' ), true ) ) {
			// Đợi 60 giây để MotoPress lưu xong phòng/giá rồi mới kiểm tra & gửi.
			if ( $this->event_on( 'mphb_events', 'new' ) ) {
				wp_schedule_single_event( time() + 60, self::MPHB_CHECK, array( (int) $post->ID ) );
			}
			return;
		}

		if ( $this->event_on( 'mphb_events', $new_status ) ) {
			$label = self::MPHB_STATUSES[ $new_status ] ?? $new_status;
			$this->dispatch( $this->mphb_message( (int) $post->ID, 'Đặt phòng chuyển sang “' . $label . '”' ) );
		}
	}

	public function mphb_check_new( $booking_id ) {
		$this->mphb_send_new( (int) $booking_id );
	}

	private function mphb_send_new( $booking_id ) {
		if ( ! $this->event_on( 'mphb_events', 'new' ) || get_post_meta( $booking_id, '_bnotify_notified', true ) ) {
			return;
		}
		update_post_meta( $booking_id, '_bnotify_notified', time() );
		$this->dispatch( $this->mphb_message( $booking_id, 'Đặt phòng mới' ) );
	}

	private function mphb_load( $booking_id ) {
		if ( function_exists( 'MPHB' ) ) {
			$mphb = MPHB();
			if ( is_object( $mphb ) && method_exists( $mphb, 'getBookingRepository' ) ) {
				$booking = $mphb->getBookingRepository()->findById( $booking_id, true );
				if ( $booking ) {
					return $booking;
				}
			}
		}
		return null;
	}

	private function mphb_price( $amount ) {
		if ( '' === $amount || null === $amount ) {
			return '';
		}
		if ( function_exists( 'mphb_format_price' ) ) {
			return $this->plain( mphb_format_price( $amount ) );
		}
		return number_format_i18n( (float) $amount ) . ' đ';
	}

	private function mphb_message( $booking_id, $event ) {
		$booking  = $this->mphb_load( $booking_id );
		$customer = $this->call( $booking, 'getCustomer', null );
		$meta     = function ( $key ) use ( $booking_id ) {
			return (string) get_post_meta( $booking_id, $key, true );
		};

		// Khách hàng (ưu tiên API, dự phòng đọc post meta).
		$name = $this->call( $customer, 'getName' );
		if ( ! $name ) {
			$name = trim( $meta( 'mphb_first_name' ) . ' ' . $meta( 'mphb_last_name' ) );
		}
		$phone = $this->call( $customer, 'getPhone' );
		$phone = $phone ? $phone : $meta( 'mphb_phone' );
		$email = $this->call( $customer, 'getEmail' );
		$email = $email ? $email : $meta( 'mphb_email' );

		// Ngày nhận / trả phòng.
		$in  = $this->call( $booking, 'getCheckInDate', null );
		$out = $this->call( $booking, 'getCheckOutDate', null );
		if ( ! $in instanceof DateTimeInterface && $meta( 'mphb_check_in_date' ) ) {
			$in = date_create( $meta( 'mphb_check_in_date' ) );
		}
		if ( ! $out instanceof DateTimeInterface && $meta( 'mphb_check_out_date' ) ) {
			$out = date_create( $meta( 'mphb_check_out_date' ) );
		}
		$nights = ( $in instanceof DateTimeInterface && $out instanceof DateTimeInterface ) ? $in->diff( $out )->days : '';

		// Phòng.
		$rooms = array();
		foreach ( (array) $this->call( $booking, 'getReservedRooms', array() ) as $rr ) {
			$type   = get_the_title( (int) $this->call( $rr, 'getRoomTypeId', 0 ) );
			$room   = get_the_title( (int) $this->call( $rr, 'getRoomId', 0 ) );
			$adults = (int) $this->call( $rr, 'getAdults', 0 );
			$kids   = (int) $this->call( $rr, 'getChildren', 0 );
			$line   = '🛏 ' . ( $type ? $type : $room );
			if ( $type && $room && $room !== $type ) {
				$line .= ' (' . $room . ')';
			}
			$guests = array();
			if ( $adults ) {
				$guests[] = $adults . ' người lớn';
			}
			if ( $kids ) {
				$guests[] = $kids . ' trẻ em';
			}
			if ( $guests ) {
				$line .= ' — ' . implode( ', ', $guests );
			}
			$rooms[] = $line;
		}

		$total = $this->call( $booking, 'getTotalPrice', null );
		if ( null === $total || '' === $total ) {
			$total = $meta( 'mphb_total_price' );
		}

		$note = $this->call( $booking, 'getNote' );
		$note = $note ? $note : $meta( 'mphb_note' );

		$status = get_post_status( $booking_id );

		$vars = array(
			'event'      => $event,
			'booking_id' => $booking_id,
			'status'     => self::MPHB_STATUSES[ $status ] ?? $status,
			'customer'   => $name,
			'phone'      => $phone,
			'email'      => $email,
			'check_in'   => $in instanceof DateTimeInterface ? $in->format( 'd/m/Y' ) : '',
			'check_out'  => $out instanceof DateTimeInterface ? $out->format( 'd/m/Y' ) : '',
			'nights'     => $nights,
			'rooms'      => implode( "\n", $rooms ),
			'total'      => $this->mphb_price( $total ),
			'note'       => $note,
			'admin_url'  => admin_url( 'post.php?post=' . $booking_id . '&action=edit' ),
		);

		return apply_filters( 'bnotify_mphb_message', $this->render( self::settings()['mphb_template'], $vars ), $booking_id, $event );
	}

	/* ------------------------------------------------------------------ *
	 * Log
	 * ------------------------------------------------------------------ */

	private function log( $status, $msg ) {
		$log = get_option( self::LOG_OPT, array() );
		array_unshift( $log, array( 't' => wp_date( 'H:i:s d/m/Y' ), 's' => $status, 'm' => $msg ) );
		update_option( self::LOG_OPT, array_slice( $log, 0, 30 ), false );
	}

	/* ------------------------------------------------------------------ *
	 * Admin
	 * ------------------------------------------------------------------ */

	public function admin_menu() {
		add_options_page( 'B-Notify for Zalo', 'B-Notify for Zalo', 'manage_options', 'b-notify', array( $this, 'render_page' ) );
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=b-notify' ) ) . '">Cài đặt</a>' );
		return $links;
	}

	private function redirect( $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php?page=b-notify' ) ) );
		exit;
	}

	public function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'bnotify_test' );
		$r = $this->send_text( '✅ Tin nhắn thử từ ' . get_bloginfo( 'name' ) . ' lúc ' . wp_date( 'H:i d/m/Y' ) );
		// Lưu thông báo vào transient thay vì truyền qua URL.
		set_transient( 'bnotify_msg_' . get_current_user_id(), is_wp_error( $r ) ? 'Lỗi: ' . $r->get_error_message() : 'Đã gửi tin thử thành công.', 60 );
		$this->redirect( array() );
	}

	public function handle_get_chats() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'bnotify_get_chats' );
		$me = $this->api( 'getMe' );
		// Long polling: chờ tối đa 20 giây để kịp nhắn vào nhóm sau khi bấm nút
		// (tổng thời gian vẫn dưới giới hạn 30 giây mặc định của PHP).
		$r = $this->api( 'getUpdates', array( 'timeout' => '20' ), 25 );
		// Zalo trả 408 khi hết thời gian chờ mà không có tin mới: không phải lỗi thật.
		if ( is_wp_error( $r ) && 0 === strpos( $r->get_error_message(), '408' ) ) {
			$r = array();
		}
		$found = array();
		if ( ! is_wp_error( $r ) ) {
			$items = isset( $r['message'] ) ? array( $r ) : ( is_array( $r ) ? $r : array() );
			foreach ( $items as $u ) {
				$m = $u['message'] ?? null;
				if ( ! $m || empty( $m['chat']['id'] ) ) {
					continue;
				}
				$found[ $m['chat']['id'] ] = array(
					'type' => $m['chat']['chat_type'] ?? '',
					'from' => $m['from']['display_name'] ?? '',
					'text' => $m['text'] ?? '',
				);
			}
		}
		set_transient(
			'bnotify_chats_' . get_current_user_id(),
			array(
				'me'    => is_wp_error( $me ) ? $me->get_error_message() : $me,
				'error' => is_wp_error( $r ) ? $r->get_error_message() : '',
				'found' => $found,
			),
			300
		);
		$this->redirect( array() );
	}

	public function handle_clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'bnotify_clear_log' );
		delete_option( self::LOG_OPT );
		$this->redirect( array() );
	}

	/**
	 * Một khối cài đặt cho WooCommerce / MotoPress.
	 *
	 * @param array $events key => nhãn (nhãn đã được escape, có thể chứa <strong>).
	 */
	private function render_events_section( $title, $active, $prefix, $events, $vars, $hint ) {
		$s        = self::settings();
		$selected = (array) $s[ $prefix . '_events' ];
		$name     = self::OPT;
		$on       = ! empty( $s[ $prefix . '_enabled' ] );
		$box_id   = 'bnotify-box-' . $prefix;
		?>
		<div class="bnotify-section">
			<label class="bnotify-switch-row">
				<span class="bnotify-switch">
					<input type="checkbox" class="bnotify-toggle" data-target="<?php echo esc_attr( $box_id ); ?>" name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $prefix ); ?>_enabled]" value="1" <?php checked( $on ); ?>>
					<span class="bnotify-slider"></span>
				</span>
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php if ( ! $active ) : ?>
					<span class="bnotify-muted">— plugin chưa được kích hoạt trên site này</span>
				<?php endif; ?>
			</label>
		<div id="<?php echo esc_attr( $box_id ); ?>" <?php echo $on ? '' : 'hidden'; ?>>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">Gửi thông báo khi</th>
				<td>
					<?php foreach ( $events as $key => $label ) : ?>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $prefix ); ?>_events][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( (string) $key, $selected, true ) ); ?>> <?php echo wp_kses( $label, array( 'strong' => array() ) ); ?></label>
					<?php endforeach; ?>
					<p class="description"><?php echo esc_html( $hint ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="bnotify_<?php echo esc_attr( $prefix ); ?>_template">Mẫu tin nhắn</label></th>
				<td>
					<textarea id="bnotify_<?php echo esc_attr( $prefix ); ?>_template" name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $prefix ); ?>_template]" rows="10" class="large-text"><?php echo esc_textarea( $s[ $prefix . '_template' ] ); ?></textarea>
					<p class="description">Biến: <code><?php echo esc_html( $vars ); ?></code><br>Dòng nào có biến trống (vd. khách không ghi chú) sẽ tự ẩn.</p>
				</td>
			</tr>
		</table>
		</div>
		</div>
		<?php
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = self::settings();
		$has_token = (bool) $this->token();
		$const     = defined( 'BNOTIFY_BOT_TOKEN' ) && BNOTIFY_BOT_TOKEN;
		$sources   = array(
			'cf7'       => 'Contact Form 7',
			'wpforms'   => 'WPForms',
			'elementor' => 'Elementor Pro Forms',
			'gravity'   => 'Gravity Forms',
			'fluent'    => 'Fluent Forms',
		);
		?>
		<div class="wrap">
			<h1>B-Notify for Zalo</h1>

			<?php
			$notice = get_transient( 'bnotify_msg_' . get_current_user_id() );
			if ( $notice ) :
				delete_transient( 'bnotify_msg_' . get_current_user_id() );
				?>
				<div class="notice notice-info is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<?php
			$data = get_transient( 'bnotify_chats_' . get_current_user_id() );
			if ( $data ) :
				delete_transient( 'bnotify_chats_' . get_current_user_id() );
				?>
				<div class="notice notice-info"><div style="padding:8px 0">
					<strong>Bot:</strong>
					<?php
					if ( is_array( $data['me'] ) ) {
						echo esc_html( ( $data['me']['account_name'] ?? '' ) . ' — can_join_groups: ' . ( ! empty( $data['me']['can_join_groups'] ) ? 'true' : 'false' ) );
					} else {
						echo esc_html( $data['me'] );
					}
					?>
					<br>
					<?php if ( $data['error'] ) : ?>
						<span style="color:#b32d2e">getUpdates lỗi: <?php echo esc_html( $data['error'] ); ?> (nếu bot đang đặt webhook thì getUpdates không dùng được).</span>
					<?php elseif ( ! $data['found'] ) : ?>
						Không có tin nhắn mới trong 20 giây chờ. Bấm “Lấy chat_id”, rồi <strong>trong vòng 20 giây</strong> nhắn vào nhóm một tin có tag bot (@TênBot).
					<?php else : ?>
						<table class="widefat striped" style="margin-top:8px"><thead><tr><th>chat_id</th><th>Loại</th><th>Người gửi</th><th>Tin nhắn</th></tr></thead><tbody>
						<?php foreach ( $data['found'] as $id => $c ) : ?>
							<tr><td><code><?php echo esc_html( $id ); ?></code></td><td><?php echo esc_html( $c['type'] ); ?></td><td><?php echo esc_html( $c['from'] ); ?></td><td><?php echo esc_html( $c['text'] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					<?php endif; ?>
				</div></div>
				<?php
			endif;
			?>

			<form method="post" action="options.php">
				<?php settings_fields( 'b-notify' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="bnotify_token">Bot Token</label></th>
						<td>
							<?php if ( $const ) : ?>
								<em>Đang dùng hằng số <code>BNOTIFY_BOT_TOKEN</code> trong wp-config.php.</em>
							<?php else : ?>
								<input type="password" id="bnotify_token" name="<?php echo esc_attr( self::OPT ); ?>[token]" class="regular-text" autocomplete="off" placeholder="<?php echo $has_token ? esc_attr( '•••••••• (đã lưu — để trống để giữ nguyên)' ) : '123456789:abc...'; ?>">
								<p class="description">Lấy tại bot.zaloplatforms.com. Có thể khai báo <code>define( 'BNOTIFY_BOT_TOKEN', '...' );</code> trong wp-config.php thay vì lưu ở đây.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bnotify_chat_ids">Chat ID nhận tin</label></th>
						<td>
							<textarea id="bnotify_chat_ids" name="<?php echo esc_attr( self::OPT ); ?>[chat_ids]" rows="3" class="large-text code"><?php echo esc_textarea( $s['chat_ids'] ); ?></textarea>
							<p class="description">Mỗi dòng 1 chat_id (nhóm hoặc cá nhân). Dùng nút “Lấy chat_id” bên dưới để tìm.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bnotify_template">Mẫu tin nhắn</label></th>
						<td>
							<textarea id="bnotify_template" name="<?php echo esc_attr( self::OPT ); ?>[template]" rows="6" class="large-text"><?php echo esc_textarea( $s['template'] ); ?></textarea>
							<p class="description">Biến: <code>{form_name}</code> <code>{fields}</code> <code>{page_url}</code> <code>{site_name}</code> <code>{time}</code> <code>{ip}</code>. Tối đa 2000 ký tự (phần thừa bị cắt).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Nguồn form</th>
						<td>
							<?php foreach ( $sources as $key => $label ) : ?>
								<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[sources][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['sources'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Gửi nền</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[async]" value="1" <?php checked( $s['async'] ); ?>> Gửi qua WP-Cron để form không bị chậm (bỏ chọn nếu site tắt WP-Cron mà không có cron hệ thống)</label></td>
					</tr>
				</table>

				<style>
					.bnotify-section{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 18px;margin:12px 0;max-width:1000px}
					.bnotify-switch-row{display:flex;align-items:center;gap:10px;font-size:14px;cursor:pointer}
					.bnotify-muted{color:#646970;font-weight:normal;font-size:13px}
					.bnotify-switch{position:relative;display:inline-block;width:40px;height:22px;flex:none}
					.bnotify-switch input{opacity:0;width:0;height:0;position:absolute}
					.bnotify-slider{position:absolute;inset:0;background:#c3c4c7;border-radius:22px;transition:.2s}
					.bnotify-slider:before{content:"";position:absolute;width:16px;height:16px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}
					.bnotify-switch input:checked+.bnotify-slider{background:#2271b1}
					.bnotify-switch input:checked+.bnotify-slider:before{transform:translateX(18px)}
					.bnotify-switch input:focus-visible+.bnotify-slider{box-shadow:0 0 0 2px #fff,0 0 0 4px #2271b1}
					.bnotify-section .form-table{margin-top:4px}
				</style>
				<h2 class="title">Tích hợp khác</h2>
				<p class="description">Bật công tắc của phần nào website cần dùng; phần đang tắt sẽ không gửi tin và được ẩn đi.</p>
				<?php
				$woo_statuses =function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(
					'wc-pending'    => 'Chờ thanh toán',
					'wc-processing' => 'Đang xử lý',
					'wc-on-hold'    => 'Tạm giữ',
					'wc-completed'  => 'Đã hoàn thành',
					'wc-cancelled'  => 'Đã huỷ',
					'wc-refunded'   => 'Đã hoàn tiền',
					'wc-failed'     => 'Thất bại',
				);
				$this->render_events_section(
					'WooCommerce',
					class_exists( 'WooCommerce' ),
					'woo',
					array( 'new' => '<strong>Đơn hàng mới</strong> (ngay khi khách đặt)' ) + array_combine(
						array_map(
							function ( $k ) {
								return preg_replace( '/^wc-/', '', $k );
							},
							array_keys( $woo_statuses )
						),
						array_map(
							function ( $v ) {
								return 'Chuyển sang “' . esc_html( $v ) . '”';
							},
							array_values( $woo_statuses )
						)
					),
					'{event} {order_id} {status} {customer} {phone} {email} {address} {items} {shipping} {total} {payment} {note} {admin_url} {site_name} {time}',
					'Với thanh toán khi nhận hàng (COD), đơn thường chuyển ngay sang “Đang xử lý” sau khi đặt. Bật cả “Đơn hàng mới” lẫn “Đang xử lý” sẽ nhận 2 tin.'
				);

				$mphb_events = array( 'new' => '<strong>Đặt phòng mới</strong>' );
				foreach ( self::MPHB_STATUSES as $k => $v ) {
					$mphb_events[ $k ] = 'Chuyển sang “' . esc_html( $v ) . '”';
				}
				$this->render_events_section(
					'MotoPress Hotel Booking',
					function_exists( 'MPHB' ),
					'mphb',
					$mphb_events,
					'{event} {booking_id} {status} {customer} {phone} {email} {check_in} {check_out} {nights} {rooms} {total} {note} {admin_url} {site_name} {time}',
					'Đặt phòng mới thường được gửi ngay; riêng đặt phòng do admin tạo trong trang quản trị sẽ được gửi sau khoảng 1 phút.'
				);
				?>

				<?php submit_button(); ?>
			</form>

			<hr>
			<p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
					<input type="hidden" name="action" value="bnotify_get_chats"><?php wp_nonce_field( 'bnotify_get_chats' ); ?>
					<?php submit_button( 'Lấy chat_id', 'secondary', 'submit', false ); ?>
					<span class="description">Bấm xong, nhắn vào nhóm (tag bot) trong vòng 20 giây; trang sẽ tự hiện kết quả.</span>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
					<input type="hidden" name="action" value="bnotify_test"><?php wp_nonce_field( 'bnotify_test' ); ?>
					<?php submit_button( 'Gửi tin thử', 'secondary', 'submit', false ); ?>
				</form>
			</p>

			<h2>Nhật ký gửi gần đây</h2>
			<?php $log = get_option( self::LOG_OPT, array() ); ?>
			<?php if ( ! $log ) : ?>
				<p>Chưa có.</p>
			<?php else : ?>
				<table class="widefat striped"><tbody>
				<?php foreach ( $log as $row ) : ?>
					<tr><td style="width:150px"><?php echo esc_html( $row['t'] ); ?></td><td style="width:60px;color:<?php echo 'ok' === $row['s'] ? '#008a20' : '#b32d2e'; ?>"><?php echo esc_html( strtoupper( $row['s'] ) ); ?></td><td><?php echo esc_html( $row['m'] ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bnotify_clear_log"><?php wp_nonce_field( 'bnotify_clear_log' ); ?>
					<?php submit_button( 'Xoá nhật ký', 'link', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<script>
				document.querySelectorAll('.bnotify-toggle').forEach(function (el) {
					el.addEventListener('change', function () {
						var box = document.getElementById(el.dataset.target);
						if (box) { box.hidden = !el.checked; }
					});
				});
			</script>

			<hr style="margin-top:32px">
			<p class="description" style="text-align:center">
				<strong>B-Notify for Zalo</strong> v<?php echo esc_html( get_file_data( __FILE__, array( 'v' => 'Version' ) )['v'] ); ?>
				— Phát triển bởi <a href="https://seodongnai.com" target="_blank" rel="noopener">Tuấn Bảo</a>
				· <a href="https://seodongnai.com" target="_blank" rel="noopener">seodongnai.com</a>
			</p>
		</div>
		<?php
	}
}

BNotify_Plugin::instance();

// Tương thích HPOS (bảng đơn hàng mới của WooCommerce).
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

register_uninstall_hook( __FILE__, 'bnotify_uninstall' );
function bnotify_uninstall() {
	delete_option( 'bnotify_settings' );
	delete_option( 'bnotify_log' );
}
