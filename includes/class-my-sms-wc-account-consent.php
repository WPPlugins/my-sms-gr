<?php
/**
 * Consent at registration and account events: phone change and user deletion.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the consent registry in step with the customer's account.
 */
class My_SMS_WC_Account_Consent {

	const REGISTER_FLAG  = 'my_sms_wc_register_field';
	const REGISTER_PHONE = 'my_sms_wc_register_phone';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_register_form', array( __CLASS__, 'render_register_fields' ) );
		add_filter( 'woocommerce_process_registration_errors', array( __CLASS__, 'validate_registration' ) );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'save_registration' ) );
		add_action( 'update_user_meta', array( __CLASS__, 'on_user_meta_update' ), 10, 4 );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ) );
	}

	/**
	 * Mobile field and opt-in checkbox on the registration form.
	 *
	 * @return void
	 */
	public static function render_register_fields() {
		?>
		<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
			<label for="my_sms_wc_register_phone"><?php esc_html_e( 'Mobile phone (optional)', 'my-sms-gr' ); ?></label>
			<input type="tel" class="woocommerce-Input woocommerce-Input--text input-text" name="<?php echo esc_attr( self::REGISTER_PHONE ); ?>" id="my_sms_wc_register_phone" autocomplete="tel" placeholder="69XXXXXXXX" />
		</p>
		<p class="woocommerce-form-row form-row">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
				<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox" name="<?php echo esc_attr( My_SMS_WC_Consent::FIELD ); ?>" value="1" />
				<span><?php echo esc_html( My_SMS_WC_Consent::label() ); ?></span>
			</label>
			<input type="hidden" name="<?php echo esc_attr( self::REGISTER_FLAG ); ?>" value="1" />
		</p>
		<?php
	}

	/**
	 * A ticked box needs a valid mobile.
	 *
	 * @param WP_Error $errors Errors.
	 * @return WP_Error
	 */
	public static function validate_registration( $errors ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the registration nonce before this filter runs.
		if ( empty( $_POST[ self::REGISTER_FLAG ] ) || empty( $_POST[ My_SMS_WC_Consent::FIELD ] ) ) {
			return $errors;
		}
		$phone = isset( $_POST[ self::REGISTER_PHONE ] ) ? My_SMS_WC_Phone::normalize( sanitize_text_field( wp_unslash( $_POST[ self::REGISTER_PHONE ] ) ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null === $phone ) {
			$errors->add( 'my_sms_wc_phone', __( 'Enter a valid Greek mobile number (69XXXXXXXX) to receive promotional messages.', 'my-sms-gr' ) );
		}
		return $errors;
	}

	/**
	 * Store the mobile and the opt-in of a new account. Acts only when our own field was posted.
	 *
	 * @param int $user_id New user id.
	 * @return void
	 */
	public static function save_registration( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the registration nonce before woocommerce_created_customer.
		if ( empty( $_POST[ self::REGISTER_FLAG ] ) ) {
			return;
		}
		$raw   = isset( $_POST[ self::REGISTER_PHONE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::REGISTER_PHONE ] ) ) : '';
		$optin = ! empty( $_POST[ My_SMS_WC_Consent::FIELD ] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$phone = My_SMS_WC_Phone::normalize( $raw );
		if ( null === $phone ) {
			return;
		}

		My_SMS_WC_Consent::$internal_write = true;
		try {
			if ( '' === (string) get_user_meta( $user_id, 'billing_phone', true ) ) {
				update_user_meta( $user_id, 'billing_phone', $phone );
				update_user_meta( $user_id, 'billing_country', 'GR' );
			}
		} finally {
			My_SMS_WC_Consent::$internal_write = false;
		}

		if ( ! $optin ) {
			return;
		}
		$user = get_userdata( $user_id );
		My_SMS_WC_Suppression::clear( $phone );
		My_SMS_WC_Consent::upsert(
			array(
				'phone'           => $phone,
				'email'           => $user ? $user->user_email : '',
				'user_id'         => (int) $user_id,
				'first_name'      => (string) get_user_meta( $user_id, 'first_name', true ),
				'last_name'       => (string) get_user_meta( $user_id, 'last_name', true ),
				'status'          => 'yes',
				'source'          => 'registration',
				'order_id'        => 0,
				'consented_at'    => gmdate( 'Y-m-d H:i:s' ),
				'last_order_date' => null,
			)
		);
	}

	/**
	 * Whether the current request is one where a customer or admin edits the phone on purpose.
	 *
	 * Checkout, registration, REST and the plugin's own writes are excluded.
	 *
	 * @return bool
	 */
	public static function is_account_edit_context() {
		if ( My_SMS_WC_Consent::$internal_write || defined( 'WOOCOMMERCE_CHECKOUT' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only reads which form was posted; the form handlers verify their nonces.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( in_array( $action, array( 'edit_address', 'save_account_details' ), true ) ) {
			return true;
		}
		return is_admin() && ! wp_doing_ajax();
	}

	/**
	 * Whether the request is the customer's own My Account form.
	 *
	 * An administrator cannot consent on the customer's behalf.
	 *
	 * @return bool
	 */
	public static function is_customer_own_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only reads which form was posted.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return ! is_admin() && in_array( $action, array( 'edit_address', 'save_account_details' ), true );
	}

	/**
	 * Whether a registry row belongs to the user (by user id or email).
	 *
	 * @param array<string,mixed> $row     Registry row.
	 * @param int                 $user_id User id.
	 * @return bool
	 */
	public static function row_belongs_to_user( array $row, $user_id ) {
		if ( ! empty( $row['user_id'] ) && (int) $row['user_id'] === (int) $user_id ) {
			return true;
		}
		$user = get_userdata( $user_id );
		return $user && ! empty( $row['email'] ) && 0 === strcasecmp( (string) $row['email'], (string) $user->user_email );
	}

	/**
	 * Hook: billing phone about to change.
	 *
	 * @param int    $meta_id   Meta id.
	 * @param int    $user_id   User id.
	 * @param string $meta_key  Key.
	 * @param mixed  $meta_value New value.
	 * @return void
	 */
	public static function on_user_meta_update( $meta_id, $user_id, $meta_key, $meta_value ) {
		if ( 'billing_phone' !== $meta_key || ! self::is_account_edit_context() ) {
			return;
		}
		$country = (string) get_user_meta( $user_id, 'billing_country', true );
		self::handle_phone_change(
			(int) $user_id,
			My_SMS_WC_Phone::normalize( (string) get_user_meta( $user_id, 'billing_phone', true ), $country ),
			My_SMS_WC_Phone::normalize( (string) $meta_value, $country ),
			self::is_customer_own_form()
		);
	}

	/**
	 * Withdraw the old number and, when allowed, grant the new one.
	 *
	 * @param int         $user_id User id.
	 * @param string|null $old     Normalised old number.
	 * @param string|null $new_phone Normalised new number.
	 * @param bool        $grant     Whether the customer's own form may grant the new number.
	 * @return void
	 */
	public static function handle_phone_change( $user_id, $old, $new_phone, $grant = true ) {
		if ( $old === $new_phone || null === $old ) {
			return;
		}
		$old_row = My_SMS_WC_Consent::find( $old );
		if ( ! $old_row || 'yes' !== $old_row['status'] || ! self::row_belongs_to_user( $old_row, $user_id ) ) {
			return;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		unset( $old_row['id'] );
		My_SMS_WC_Consent::upsert(
			array_merge(
				$old_row,
				array(
					'status'       => 'revoked',
					'source'       => 'account_phone_change',
					'consented_at' => $now,
				)
			)
		);

		if ( ! $grant || null === $new_phone || ! apply_filters( 'my_sms_wc_grant_on_phone_change', true, $user_id ) ) {
			return;
		}
		if ( My_SMS_WC_Consent::find( $new_phone ) || My_SMS_WC_Suppression::is_suppressed( $new_phone ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		My_SMS_WC_Consent::upsert(
			array(
				'phone'           => $new_phone,
				'email'           => $user ? $user->user_email : '',
				'user_id'         => (int) $user_id,
				'first_name'      => (string) get_user_meta( $user_id, 'billing_first_name', true ),
				'last_name'       => (string) get_user_meta( $user_id, 'billing_last_name', true ),
				'status'          => 'yes',
				'source'          => 'account_phone_change',
				'order_id'        => 0,
				'consented_at'    => $now,
				'last_order_date' => null,
			)
		);
	}

	/**
	 * Hook: a user is about to be deleted. Withdraw their consent.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_delete_user( $user_id ) {
		$phone = My_SMS_WC_Consent::user_phone( $user_id );
		$row   = $phone ? My_SMS_WC_Consent::find( $phone ) : null;
		if ( ! $row || 'yes' !== $row['status'] || ! self::row_belongs_to_user( $row, (int) $user_id ) ) {
			return;
		}
		unset( $row['id'] );
		My_SMS_WC_Consent::upsert(
			array_merge(
				$row,
				array(
					'status'       => 'revoked',
					'source'       => 'user_deleted',
					'consented_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			)
		);
		delete_user_meta( $user_id, My_SMS_WC_Abandoned_Cart::TOUCH_META );
		My_SMS_WC_Abandoned_Cart::forget( $phone, false );
	}
}
