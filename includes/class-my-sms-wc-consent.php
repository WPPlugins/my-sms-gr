<?php
/**
 * Marketing consent capture and registry.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores who agreed to receive marketing messages. Latest answer per phone wins.
 */
class My_SMS_WC_Consent {

	const ORDER_META  = '_my_sms_wc_marketing_optin';
	const BLOCKS_ID   = 'my-sms-woocommerce/marketing-optin';
	const BLOCKS_META = '_wc_other/my-sms-woocommerce/marketing-optin';
	const FIELD       = 'my_sms_wc_marketing_optin';

	/**
	 * Set while the plugin itself writes customer data, so account hooks ignore it.
	 *
	 * @var bool
	 */
	public static $internal_write = false;

	/**
	 * Consent registry table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_consent';
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_init', array( __CLASS__, 'register_blocks_field' ) );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'add_classic_field' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_field' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_classic_order' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_blocks_order' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'refresh_from_order' ), 30, 4 );
		add_action( 'woocommerce_edit_account_form', array( __CLASS__, 'render_account_field' ) );
		add_action( 'woocommerce_save_account_details', array( __CLASS__, 'save_account_field' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Opt-in label shown to customers.
	 *
	 * @return string
	 */
	public static function label() {
		$custom = (string) My_SMS_WC_Settings::get( 'consent_label' );
		if ( '' !== $custom ) {
			return $custom;
		}
		return __( 'I agree to receive promotional SMS and Viber messages. I can unsubscribe at any time.', 'my-sms-gr' );
	}

	/**
	 * Register the opt-in checkbox for the Checkout block.
	 *
	 * @return void
	 */
	public static function register_blocks_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCKS_ID,
				'label'    => self::label(),
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/**
	 * Add the opt-in checkbox to the classic checkout.
	 *
	 * @param array<string,array<string,mixed>> $fields Checkout fields.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_classic_field( $fields ) {
		$fields['order'][ self::FIELD ] = array(
			'type'     => 'checkbox',
			'label'    => self::label(),
			'required' => false,
			'class'    => array( 'form-row-wide' ),
			'default'  => 0,
			'priority' => 200,
		);
		return $fields;
	}

	/**
	 * Store the classic checkbox on the order.
	 *
	 * @param WC_Order            $order Order.
	 * @param array<string,mixed> $data  Posted checkout data.
	 * @return void
	 */
	public static function save_classic_field( $order, $data ) {
		if ( is_array( $data ) && array_key_exists( self::FIELD, $data ) ) {
			$order->update_meta_data( self::ORDER_META, empty( $data[ self::FIELD ] ) ? 'no' : 'yes' );
		}
	}

	/**
	 * Read the opt-in answer from an order (classic or Blocks).
	 *
	 * @param WC_Order $order Order.
	 * @return string yes or no.
	 */
	public static function order_optin( $order ) {
		if ( 'yes' === $order->get_meta( self::ORDER_META ) ) {
			return 'yes';
		}
		$blocks = $order->get_meta( self::BLOCKS_META );
		return in_array( $blocks, array( '1', 1, true, 'yes' ), true ) ? 'yes' : 'no';
	}

	/**
	 * Classic checkout order created.
	 *
	 * @param int           $order_id Order id.
	 * @param array         $posted   Posted data.
	 * @param WC_Order|null $order    Order.
	 * @return void
	 */
	public static function on_classic_order( $order_id, $posted = array(), $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			self::record_order_consent( $order, 'checkout_classic' );
		}
	}

	/**
	 * Checkout block order created.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function on_blocks_order( $order ) {
		if ( $order instanceof WC_Order ) {
			self::record_order_consent( $order, 'checkout_blocks' );
		}
	}

	/**
	 * Copy an order's answer to the registry.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $source Source key.
	 * @return void
	 */
	public static function record_order_consent( $order, $source ) {
		$phone = My_SMS_WC_Phone::from_order( $order );
		if ( null === $phone ) {
			return;
		}
		$answer = self::order_optin( $order );
		if ( 'no' === $answer ) {
			return;
		}
		My_SMS_WC_Suppression::clear( $phone );
		$created = $order->get_date_created();
		self::upsert(
			array(
				'phone'           => $phone,
				'email'           => $order->get_billing_email(),
				'user_id'         => (int) $order->get_customer_id(),
				'first_name'      => $order->get_billing_first_name(),
				'last_name'       => $order->get_billing_last_name(),
				'status'          => 'yes',
				'source'          => $source,
				'order_id'        => (int) $order->get_id(),
				'consented_at'    => gmdate( 'Y-m-d H:i:s' ),
				'last_order_date' => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Keep name and last order date fresh for known subscribers.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Previous status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 * @return void
	 */
	public static function refresh_from_order( $order_id, $from, $to, $order = null ) {
		if ( ! in_array( My_SMS_WC_Order_Notifications::normalize_status( $to ), array( 'processing', 'completed' ), true ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		$phone = $order ? My_SMS_WC_Phone::from_order( $order ) : null;
		if ( null === $phone || ! self::find( $phone ) ) {
			return;
		}
		global $wpdb;
		$created = $order->get_date_created();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
			self::table(),
			array(
				'first_name'      => $order->get_billing_first_name(),
				'last_name'       => $order->get_billing_last_name(),
				'last_order_date' => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'phone' => $phone )
		);
	}

	/**
	 * Pick the winning row between an existing and an incoming answer.
	 *
	 * @param array<string,mixed>|null $existing Stored row.
	 * @param array<string,mixed>      $incoming New row.
	 * @return array<string,mixed> The row that should be stored.
	 */
	public static function resolve( $existing, array $incoming ) {
		if ( ! is_array( $existing ) || empty( $existing['consented_at'] ) ) {
			return $incoming;
		}
		return strcmp( (string) $incoming['consented_at'], (string) $existing['consented_at'] ) >= 0 ? $incoming : $existing;
	}

	/**
	 * Find a registry row by phone.
	 *
	 * @param string $phone Normalised phone.
	 * @return array<string,mixed>|null
	 */
	public static function find( $phone ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s', self::table(), $phone ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return $row ? $row : null;
	}

	/**
	 * Remember that the latest answer of a phone reached my-sms.gr.
	 *
	 * @param array<string,mixed> $row Outbox row of kind consent.
	 * @return void
	 */
	public static function mark_synced_from_row( $row ) {
		global $wpdb;
		if ( 'consent' !== $row['kind'] ) {
			return;
		}
		$payload = json_decode( (string) $row['payload'], true );
		if ( ! is_array( $payload ) || empty( $payload['action'] ) ) {
			return;
		}
		$wpdb->update( self::table(), array( 'synced_status' => (string) $payload['action'] ), array( 'phone' => (string) $row['bucket'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Sync state of a phone for the personal data export.
	 *
	 * @param string $phone Mobile.
	 * @return string
	 */
	public static function synced_status( $phone ) {
		$row = self::find( $phone );
		return $row && ! empty( $row['synced_status'] ) ? (string) $row['synced_status'] : __( 'not synced', 'my-sms-gr' );
	}

	/**
	 * Insert or update a registry row; the latest answer wins.
	 *
	 * @param array<string,mixed> $row Row data.
	 * @return bool Whether the incoming row was stored.
	 */
	public static function upsert( array $row ) {
		global $wpdb;
		$existing = self::find( $row['phone'] );
		$winner   = self::resolve( $existing, $row );
		if ( $winner !== $row ) {
			return false;
		}
		if ( $existing ) {
			$wpdb->update( self::table(), $row, array( 'phone' => $row['phone'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		} else {
			$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin owned table.
		}
		do_action( 'my_sms_wc_consent_changed', $row, $existing );
		return true;
	}

	/**
	 * Show the opt-in checkbox on My Account > Account details.
	 *
	 * @return void
	 */
	public static function render_account_field() {
		$user_id = get_current_user_id();
		$phone   = self::user_phone( $user_id );
		$row     = $phone ? self::find( $phone ) : null;
		$checked = $row && 'yes' === $row['status'];
		if ( null === $phone ) {
			echo '<p class="woocommerce-info">' . esc_html__( 'Add a Greek mobile number (69XXXXXXXX) to your billing address to manage promotional messages.', 'my-sms-gr' ) . '</p>';
			return;
		}
		?>
		<p class="woocommerce-form-row form-row">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
				<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox" name="<?php echo esc_attr( self::FIELD ); ?>" value="1" <?php checked( $checked ); ?> />
				<span><?php echo esc_html( self::label() ); ?></span>
			</label>
			<input type="hidden" name="my_sms_wc_account_field" value="1" />
		</p>
		<?php
	}

	/**
	 * Save the My Account checkbox.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function save_account_field( $user_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the account details nonce before this hook.
		if ( empty( $_POST['my_sms_wc_account_field'] ) ) {
			return;
		}
		$phone = self::user_phone( $user_id );
		if ( null === $phone ) {
			wc_add_notice( __( 'Your promotional message preference was not saved: add a valid Greek mobile number (69XXXXXXXX) to your billing address first.', 'my-sms-gr' ), 'error' );
			return;
		}
		$user = get_userdata( $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WooCommerce, see above.
		$opt_in = ! empty( $_POST[ self::FIELD ] );
		if ( $opt_in ) {
			My_SMS_WC_Suppression::clear( $phone );
		} elseif ( My_SMS_WC_Suppression::is_suppressed( $phone ) ) {
			return;
		}
		self::upsert(
			array(
				'phone'           => $phone,
				'email'           => $user ? $user->user_email : '',
				'user_id'         => (int) $user_id,
				'first_name'      => (string) get_user_meta( $user_id, 'billing_first_name', true ),
				'last_name'       => (string) get_user_meta( $user_id, 'billing_last_name', true ),
				'status'          => $opt_in ? 'yes' : 'revoked',
				'source'          => 'account',
				'order_id'        => 0,
				'consented_at'    => gmdate( 'Y-m-d H:i:s' ),
				'last_order_date' => null,
			)
		);
	}

	/**
	 * A user's normalised billing mobile.
	 *
	 * @param int $user_id User id.
	 * @return string|null
	 */
	public static function user_phone( $user_id ) {
		return My_SMS_WC_Phone::normalize(
			(string) get_user_meta( $user_id, 'billing_phone', true ),
			(string) get_user_meta( $user_id, 'billing_country', true )
		);
	}

	/**
	 * Suggest privacy policy text.
	 *
	 * @return void
	 */
	public static function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'my-sms.gr – SMS & Viber Notifications for WooCommerce', 'my-sms-gr' ),
			wp_kses_post(
				'<p>' . __( 'When a message is sent, the customer\'s mobile number and the message text are transmitted to my-sms.gr, which delivers the SMS or Viber message. If a customer ticks the marketing opt-in box, we store their phone number, email, name, the time and the source of the consent so we can send them promotional messages until they withdraw it. Every promotional message contains an unsubscribe link.', 'my-sms-gr' ) . '</p><p>' . __( 'If contact syncing is enabled, the mobile number, the name, the consent record and the segments the customer belongs to (for example customers who bought a product or left a cart) are sent to my-sms.gr, and the queued calls are kept in a local table: finished entries for 30 days and failed ones for 90 days. When data is erased or an account is deleted, the consent is withdrawn at my-sms.gr and only the bare mobile number stays in the local queue until it is pruned.', 'my-sms-gr' ) . '</p><p>' . __( 'When a customer\'s personal data is erased, all consent data is deleted. Only a one-way keyed hash of the mobile number is kept, to make sure the number is not added to marketing campaigns again. It cannot be reversed and is not included in data exports.', 'my-sms-gr' ) . '</p>'
			)
		);
	}

	/**
	 * Register the personal data exporter.
	 *
	 * @param array<string,array<string,mixed>> $exporters Exporters.
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_exporter( $exporters ) {
		$exporters['my-sms-woocommerce'] = array(
			'exporter_friendly_name' => __( 'Marketing consent (my-sms)', 'my-sms-gr' ),
			'callback'               => array( __CLASS__, 'export_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal data eraser.
	 *
	 * @param array<string,array<string,mixed>> $erasers Erasers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_eraser( $erasers ) {
		$erasers['my-sms-woocommerce'] = array(
			'eraser_friendly_name' => __( 'Marketing consent (my-sms)', 'my-sms-gr' ),
			'callback'             => array( __CLASS__, 'erase_data' ),
		);
		return $erasers;
	}

	/**
	 * Rows for an email address.
	 *
	 * @param string $email Email address.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows_by_email( $email ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', self::table(), $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Personal data exporter callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array{data:array,done:bool}
	 */
	public static function export_data( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature required by the exporter API.
		$items = array();
		foreach ( self::rows_by_email( $email ) as $row ) {
			$items[] = array(
				'group_id'    => 'my-sms-consent',
				'group_label' => __( 'Marketing consent (my-sms)', 'my-sms-gr' ),
				'item_id'     => 'my-sms-consent-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Phone', 'my-sms-gr' ),
						'value' => $row['phone'],
					),
					array(
						'name'  => __( 'Status', 'my-sms-gr' ),
						'value' => $row['status'],
					),
					array(
						'name'  => __( 'Date (UTC)', 'my-sms-gr' ),
						'value' => $row['consented_at'],
					),
					array(
						'name'  => __( 'Source', 'my-sms-gr' ),
						'value' => $row['source'],
					),
				),
			);
			$last    = count( $items ) - 1;
			foreach ( My_SMS_WC_Sync::export_fields( $row['phone'] ) as $field ) {
				$items[ $last ]['data'][] = $field;
			}
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Personal data eraser callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array<string,mixed>
	 */
	public static function erase_data( $email, $page = 1 ) {
		global $wpdb;
		$removed = 0;
		$phones  = array();
		if ( 1 === (int) $page ) {
			$user = get_user_by( 'email', $email );
			My_SMS_WC_Sync::queue_erasure( My_SMS_WC_Sync::phones_for_email( $email ), $user ? array( (int) $user->ID ) : array() );
		}
		foreach ( self::rows_by_email( $email ) as $row ) {
			$phones[] = $row['phone'];
			$removed += (int) $wpdb->delete( self::table(), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		}

		$per_page = 20;
		$orders   = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => $per_page,
				'paged'         => (int) $page,
				'return'        => 'objects',
			)
		);
		foreach ( $orders as $order ) {
			$order_phone = My_SMS_WC_Phone::from_order( $order );
			if ( null !== $order_phone ) {
				$phones[] = $order_phone;
			}
			foreach ( array( self::ORDER_META, My_SMS_WC_Order_Notifications::SENT_META, My_SMS_WC_Admin_Notifications::NOTIFIED_META, My_SMS_WC_Admin_Notifications::CANCELLED_META ) as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->save_meta_data();
		}

		$phones = array_unique( $phones );
		foreach ( $phones as $phone ) {
			My_SMS_WC_Suppression::suppress( $phone );
		}

		$messages = array();
		if ( $phones ) {
			$messages[] = __( 'Only a one-way hash of the mobile number was kept, so the number is never added to marketing campaigns again. It cannot be turned back into the number.', 'my-sms-gr' );
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => (bool) $phones,
			'messages'       => $messages,
			'done'           => count( $orders ) < $per_page,
		);
	}
}
