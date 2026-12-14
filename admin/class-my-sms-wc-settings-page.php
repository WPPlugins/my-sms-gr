<?php
/**
 * Connection, customer and admin notification settings screens.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings API registration and form rendering.
 */
class My_SMS_WC_Settings_Page {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_my_sms_wc_test_connection', array( __CLASS__, 'handle_test_connection' ) );
		add_action( 'wp_ajax_my_sms_wc_tracking_meta_keys', array( __CLASS__, 'ajax_tracking_meta_keys' ) );
		foreach ( array( 'my_sms_wc_connection', 'my_sms_wc_customers', 'my_sms_wc_admin' ) as $group ) {
			add_filter( 'option_page_capability_' . $group, array( __CLASS__, 'settings_capability' ) );
		}
	}

	/**
	 * AJAX: meta keys found on the latest orders.
	 *
	 * @return void
	 */
	public static function ajax_tracking_meta_keys() {
		check_ajax_referer( 'my_sms_wc_tracking_meta_keys', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'my-sms-gr' ) ), 403 );
		}
		wp_send_json_success( array( 'keys' => My_SMS_WC_Tracking_Meta_Keys::discover() ) );
	}

	/**
	 * Capability required to save the plugin settings through options.php.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Register the three option groups.
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			'my_sms_wc_connection',
			My_SMS_WC_Settings::OPTION_CONNECTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'My_SMS_WC_Settings', 'sanitize_connection' ),
				'default'           => My_SMS_WC_Settings::defaults(),
			)
		);
		register_setting(
			'my_sms_wc_customers',
			My_SMS_WC_Settings::OPTION_STATUSES,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'My_SMS_WC_Settings', 'sanitize_statuses' ),
				'default'           => array(),
			)
		);
		register_setting(
			'my_sms_wc_customers',
			My_SMS_WC_Settings::OPTION_EVENTS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'My_SMS_WC_Settings', 'sanitize_customer_events' ),
				'default'           => array(),
			)
		);
		register_setting(
			'my_sms_wc_admin',
			My_SMS_WC_Settings::OPTION_ADMIN,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'My_SMS_WC_Settings', 'sanitize_admin' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Handle the "Test connection" button.
	 *
	 * @return void
	 */
	public static function handle_test_connection() {
		check_admin_referer( 'my_sms_wc_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}

		My_SMS_WC_API_Client::flush_cache();
		$client  = new My_SMS_WC_API_Client();
		$balance = $client->balance();
		$senders = $balance->is_sent() ? $client->sender_names( true ) : null;

		if ( $balance->is_sent() ) {
			$count   = $senders && $senders->is_sent() && isset( $senders->data['sender_names'] ) ? count( (array) $senders->data['sender_names'] ) : 0;
			$message = sprintf(
				/* translators: 1: balance, 2: number of sender names. */
				__( 'Connection successful. Balance: %1$s. Sender names found: %2$d.', 'my-sms-gr' ),
				number_format_i18n( (float) $balance->data['balance'], 2 ),
				$count
			);
			set_transient(
				'my_sms_wc_test_' . get_current_user_id(),
				array(
					'ok'      => true,
					'message' => $message,
				),
				MINUTE_IN_SECONDS
			);
		} else {
			set_transient(
				'my_sms_wc_test_' . get_current_user_id(),
				array(
					'ok'      => false,
					'message' => $balance->message,
				),
				MINUTE_IN_SECONDS
			);
		}
		My_SMS_WC_Notices::remove( 'unauthorized' );

		wp_safe_redirect( My_SMS_WC_Admin::url( 'connection' ) );
		exit;
	}

	/**
	 * Render the connection tab.
	 *
	 * @return void
	 */
	public static function render_connection() {
		$settings    = My_SMS_WC_Settings::all();
		$presets     = My_SMS_WC_Courier_Tracking::link_presets();
		$preset_slug = '';
		if ( '' !== (string) $settings['tracking_url_template'] ) {
			$preset_slug = 'custom';
			foreach ( $presets as $slug => $preset ) {
				if ( $preset['url'] === $settings['tracking_url_template'] ) {
					$preset_slug = $slug;
					break;
				}
			}
		}
		$client  = new My_SMS_WC_API_Client();
		$has     = $client->has_token();
		$senders = array();
		$error   = '';

		$test = get_transient( 'my_sms_wc_test_' . get_current_user_id() );
		if ( is_array( $test ) ) {
			delete_transient( 'my_sms_wc_test_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
				$test['ok'] ? 'success' : 'error',
				esc_html( $test['message'] )
			);
		}

		if ( $has ) {
			$result = $client->sender_names();
			if ( $result->is_sent() && isset( $result->data['sender_names'] ) ) {
				$senders = (array) $result->data['sender_names'];
			} else {
				$error = $result->message;
			}
			if ( false === get_transient( 'my_sms_wc_balance' ) ) {
				$client->balance();
			}
		}
		$balance = get_transient( 'my_sms_wc_balance' );
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'my_sms_wc_connection' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="my-sms-wc-token"><?php esc_html_e( 'API token', 'my-sms-gr' ); ?></label></th>
					<td>
						<input type="password" id="my-sms-wc-token" class="regular-text" autocomplete="new-password" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[token]" value="" placeholder="<?php echo esc_attr( $has ? My_SMS_WC_Settings::masked_token() : '' ); ?>" />
						<p class="description">
							<?php
							if ( $has ) {
								printf(
									/* translators: %s: masked token. */
									esc_html__( 'A token is saved (%s). Leave empty to keep it.', 'my-sms-gr' ),
									esc_html( My_SMS_WC_Settings::masked_token() )
								);
							} else {
								esc_html_e( 'Paste the API token from your my-sms.gr account (API section).', 'my-sms-gr' );
							}
							?>
						</p>
						<?php if ( $has ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[remove_token]" value="1" /> <?php esc_html_e( 'Remove the saved token', 'my-sms-gr' ); ?></label>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-sender"><?php esc_html_e( 'Sender name', 'my-sms-gr' ); ?></label></th>
					<td>
						<?php if ( $senders ) : ?>
							<select id="my-sms-wc-sender" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[sender_id]">
								<option value=""><?php esc_html_e( 'First available sender', 'my-sms-gr' ); ?></option>
								<?php foreach ( $senders as $sender ) : ?>
									<option value="<?php echo esc_attr( $sender['short_id'] ); ?>" <?php selected( (string) $settings['sender_id'], (string) $sender['short_id'] ); ?>>
										<?php echo esc_html( self::sender_label( $sender ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<input type="hidden" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[sender_id]" value="<?php echo esc_attr( $settings['sender_id'] ); ?>" />
							<p class="description">
								<?php
								echo $has && '' !== $error
									? esc_html( sprintf( /* translators: %s: error message. */ __( 'Sender names could not be loaded: %s', 'my-sms-gr' ), $error ) )
									: esc_html__( 'Save a valid token to load your sender names.', 'my-sms-gr' );
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-channel"><?php esc_html_e( 'Channel', 'my-sms-gr' ); ?></label></th>
					<td>
						<select id="my-sms-wc-channel" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[channel]">
							<option value="sms" <?php selected( $settings['channel'], 'sms' ); ?>><?php esc_html_e( 'SMS', 'my-sms-gr' ); ?></option>
							<option value="viber" <?php selected( $settings['channel'], 'viber' ); ?>><?php esc_html_e( 'Viber', 'my-sms-gr' ); ?></option>
							<option value="viber_sms" <?php selected( $settings['channel'], 'viber_sms' ); ?>><?php esc_html_e( 'Viber with SMS fallback', 'my-sms-gr' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-low"><?php esc_html_e( 'Low balance warning', 'my-sms-gr' ); ?></label></th>
					<td>
						<input type="text" id="my-sms-wc-low" class="small-text" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[low_balance]" value="<?php echo esc_attr( $settings['low_balance'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Show an admin notice when the balance drops below this amount.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-tracking"><?php esc_html_e( 'Tracking number meta key', 'my-sms-gr' ); ?></label></th>
					<td>
						<input type="text" id="my-sms-wc-tracking" class="regular-text" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[tracking_meta_key]" value="<?php echo esc_attr( $settings['tracking_meta_key'] ); ?>" />
						<span class="my-sms-wc-tracking-status" aria-live="polite"></span>
						<br />
						<select id="my-sms-wc-tracking-keys" class="my-sms-wc-tracking-keys" aria-label="<?php esc_attr_e( 'Tracking number meta keys found on your recent orders', 'my-sms-gr' ); ?>">
							<option value=""><?php esc_html_e( 'Choose from your recent orders…', 'my-sms-gr' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Optional order meta key holding the tracking number, used by the {tracking_number} variable. The list shows the meta keys of your last 20 orders with a sample value. Leave empty for automatic detection: WooCommerce Shipment Tracking and the courier plugins listed below are detected automatically.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-tracking-preset"><?php esc_html_e( 'Tracking link template', 'my-sms-gr' ); ?></label></th>
					<td>
						<select id="my-sms-wc-tracking-preset" class="my-sms-wc-tracking-preset">
							<option value=""<?php selected( $preset_slug, '' ); ?>><?php esc_html_e( 'Automatic (from the detected courier plugin)', 'my-sms-gr' ); ?></option>
							<?php foreach ( $presets as $slug => $preset ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" data-url="<?php echo esc_attr( $preset['url'] ); ?>"<?php selected( $preset_slug, $slug ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
							<?php endforeach; ?>
							<option value="custom"<?php selected( $preset_slug, 'custom' ); ?>><?php esc_html_e( 'Custom link', 'my-sms-gr' ); ?></option>
						</select>
						<input type="text" id="my-sms-wc-tracking-url" class="large-text" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[tracking_url_template]" value="<?php echo esc_attr( $settings['tracking_url_template'] ); ?>" />
						<p class="my-sms-wc-tracking-example" aria-live="polite"></p>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: comma separated list of courier names. */
									__( 'Link used by the {tracking_url} variable when the courier plugin gives only a number. Pick a ready courier link or write your own and put {tracking_number} where the number goes; your own link overrides the ready one. Leave empty to use the link of the detected courier plugin. {tracking_url} stays empty when the order has no tracking number. Courier plugins detected automatically: %s.', 'my-sms-gr' ),
									implode( ', ', My_SMS_WC_Courier_Tracking::labels() )
								)
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-consent"><?php esc_html_e( 'Marketing opt-in text', 'my-sms-gr' ); ?></label></th>
					<td>
						<input type="text" id="my-sms-wc-consent" class="large-text" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[consent_label]" value="<?php echo esc_attr( $settings['consent_label'] ); ?>" placeholder="<?php echo esc_attr( My_SMS_WC_Consent::label() ); ?>" />
						<p class="description"><?php esc_html_e( 'Label of the unchecked checkbox shown at checkout and in My Account. Leave empty for the default text.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall', 'my-sms-gr' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( My_SMS_WC_Settings::OPTION_CONNECTION ); ?>[delete_data]" value="1" <?php checked( $settings['delete_data'], 'yes' ); ?> /> <?php esc_html_e( 'Delete all plugin data (settings, consent registry, campaigns) when the plugin is deleted', 'my-sms-gr' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<?php if ( $has ) : ?>
			<h2><?php esc_html_e( 'Connection', 'my-sms-gr' ); ?></h2>
			<p>
				<?php
				if ( false !== $balance ) {
					printf(
						/* translators: %s: account balance. */
						esc_html__( 'Current balance: %s', 'my-sms-gr' ),
						'<strong>' . esc_html( number_format_i18n( (float) $balance, 2 ) ) . '</strong>'
					);
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="my_sms_wc_test_connection" />
				<?php wp_nonce_field( 'my_sms_wc_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'my-sms-gr' ), 'secondary', 'test_connection', false ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Label for a sender option.
	 *
	 * @param array<string,mixed> $sender Sender entry from the API.
	 * @return string
	 */
	public static function sender_label( array $sender ) {
		$sms   = isset( $sender['sms_name'] ) ? (string) $sender['sms_name'] : '';
		$viber = isset( $sender['viber_name'] ) ? (string) $sender['viber_name'] : '';
		if ( '' !== $sms && '' !== $viber && $sms !== $viber ) {
			/* translators: 1: SMS sender name, 2: Viber sender name. */
			return sprintf( __( '%1$s (Viber: %2$s)', 'my-sms-gr' ), $sms, $viber );
		}
		return '' !== $sms ? $sms : $viber;
	}

	/**
	 * Render the customer notifications tab.
	 *
	 * @return void
	 */
	public static function render_customers() {
		$option    = My_SMS_WC_Settings::OPTION_STATUSES;
		$languages = My_SMS_WC_I18n::translatable_languages();
		?>
		<p><?php esc_html_e( 'Send a message to the customer when an order reaches a status. Each status sends at most one message per order. Statuses are disabled until you enable them.', 'my-sms-gr' ); ?></p>
		<?php if ( ! empty( $languages ) ) : ?>
			<?php $all_languages = My_SMS_WC_I18n::languages(); ?>
			<p>
				<?php
				$default_code = My_SMS_WC_I18n::default_language();
				echo esc_html(
					sprintf(
						/* translators: 1: multilingual plugin name, 2: default language name, 3: default language code. */
						__( '%1$s detected. The main message is used for %2$s (%3$s) and for languages without a translation. Add translations under each message.', 'my-sms-gr' ),
						My_SMS_WC_I18n::provider_label(),
						isset( $all_languages[ $default_code ] ) ? $all_languages[ $default_code ] : $default_code,
						$default_code
					)
				);
				?>
			</p>
		<?php endif; ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'my_sms_wc_customers' ); ?>
			<table class="widefat striped my-sms-wc-statuses">
				<thead>
					<tr>
						<th class="my-sms-wc-col-status"><?php esc_html_e( 'Order status', 'my-sms-gr' ); ?></th>
						<th class="my-sms-wc-col-enabled"><?php esc_html_e( 'Enabled', 'my-sms-gr' ); ?></th>
						<th><?php esc_html_e( 'Message', 'my-sms-gr' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( My_SMS_WC_Order_Notifications::statuses() as $slug => $label ) : ?>
					<?php $config = My_SMS_WC_Order_Notifications::status_config( $slug ); ?>
					<tr>
						<td><strong><?php echo esc_html( $label ); ?></strong><br /><code><?php echo esc_html( $slug ); ?></code></td>
						<td>
							<label class="screen-reader-text" for="my-sms-wc-en-<?php echo esc_attr( $slug ); ?>">
								<?php
								/* translators: %s: order status name. */
								echo esc_html( sprintf( __( 'Enable messages for %s', 'my-sms-gr' ), $label ) );
								?>
							</label>
							<input type="checkbox" id="my-sms-wc-en-<?php echo esc_attr( $slug ); ?>" name="<?php echo esc_attr( $option ); ?>[<?php echo esc_attr( $slug ); ?>][enabled]" value="1" <?php checked( $config['enabled'] ); ?> />
						</td>
						<td>
							<?php
							self::render_message_fields(
								'my-sms-wc-msg-' . $slug,
								array(
									'sms'   => $option . '[' . $slug . '][message]',
									'viber' => $option . '[' . $slug . '][viber_message]',
								),
								array(
									'sms'   => $config['message'],
									'viber' => $config['viber_message'],
								),
								3
							);
							?>
							<?php if ( ! empty( $languages ) ) : ?>
								<details class="my-sms-wc-translations">
									<summary>
										<?php
										echo esc_html(
											sprintf(
												/* translators: %d: number of languages with a translation. */
												__( 'Translations (%d filled)', 'my-sms-gr' ),
												count( array_intersect_key( $config['translations'] + $config['viber_translations'], $languages ) )
											)
										);
										?>
									</summary>
									<?php foreach ( $languages as $code => $language_label ) : ?>
										<div class="my-sms-wc-translation">
											<strong><?php echo esc_html( $language_label . ' (' . $code . ')' ); ?></strong>
											<?php
											self::render_message_fields(
												'my-sms-wc-tr-' . $slug . '-' . $code,
												array(
													'sms' => $option . '[' . $slug . '][translations][' . $code . ']',
													'viber' => $option . '[' . $slug . '][viber_translations][' . $code . ']',
												),
												array(
													'sms' => isset( $config['translations'][ $code ] ) ? $config['translations'][ $code ] : '',
													'viber' => isset( $config['viber_translations'][ $code ] ) ? $config['viber_translations'][ $code ] : '',
												),
												2,
												__( 'Empty: the main message is used.', 'my-sms-gr' )
											);
											?>
										</div>
									<?php endforeach; ?>
								</details>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<h3><?php esc_html_e( 'Available variables', 'my-sms-gr' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Click a variable to insert it into the message you are editing.', 'my-sms-gr' ); ?></p>
			<?php My_SMS_WC_Admin::chips( My_SMS_WC_Template::order_variables() ); ?>
			<h2><?php esc_html_e( 'Other messages to the customer', 'my-sms-gr' ); ?></h2>
			<?php foreach ( My_SMS_WC_Customer_Messages::events() as $event => $meta ) : ?>
				<?php self::render_customer_event( $event, $meta, $languages ); ?>
			<?php endforeach; ?>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Print the text fields of one message for the configured channel.
	 *
	 * Viber channel: the Viber text. SMS channel: the SMS text. Viber with SMS
	 * fallback: both, Viber first. Each field has its own counter.
	 *
	 * @param string               $id          Id prefix.
	 * @param array<string,string> $names       Field names, keys sms and viber.
	 * @param array<string,string> $values      Field values, keys sms and viber.
	 * @param int                  $rows        Textarea rows.
	 * @param string               $placeholder Placeholder text.
	 * @return void
	 */
	public static function render_message_fields( $id, array $names, array $values, $rows = 3, $placeholder = '' ) {
		$fields = array();
		if ( My_SMS_WC_Settings::uses_viber() ) {
			$fields['viber'] = __( 'Viber text', 'my-sms-gr' );
		}
		if ( My_SMS_WC_Settings::uses_sms() ) {
			$fields['sms'] = __( 'SMS text', 'my-sms-gr' );
		}
		$both = 2 === count( $fields );
		echo '<div class="my-sms-wc-msgset">';
		foreach ( $fields as $kind => $label ) {
			?>
			<p class="my-sms-wc-field my-sms-wc-field-<?php echo esc_attr( $kind ); ?>">
				<label for="<?php echo esc_attr( $id . '-' . $kind ); ?>" class="<?php echo $both ? 'my-sms-wc-field-label' : 'screen-reader-text'; ?>"><?php echo esc_html( $label ); ?></label>
				<textarea id="<?php echo esc_attr( $id . '-' . $kind ); ?>" class="large-text my-sms-wc-message" rows="<?php echo esc_attr( (string) $rows ); ?>" data-counter="1" data-channel="<?php echo esc_attr( $kind ); ?>" name="<?php echo esc_attr( $names[ $kind ] ); ?>"<?php echo '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''; ?>><?php echo esc_textarea( $values[ $kind ] ); ?></textarea>
				<span class="my-sms-wc-counter" aria-live="polite"></span>
			</p>
			<?php
		}
		echo '</div>';
	}

	/**
	 * Render the settings of one customer message that is not tied to a status.
	 *
	 * @param string                                 $event     Event key.
	 * @param array{label:string,description:string} $meta      Event label and description.
	 * @param array<string,string>                   $languages Extra languages, code => label.
	 * @return void
	 */
	private static function render_customer_event( $event, array $meta, array $languages ) {
		$option = My_SMS_WC_Settings::OPTION_EVENTS;
		$config = My_SMS_WC_Customer_Messages::config( $event );
		$vars   = 'welcome' === $event ? My_SMS_WC_Template::welcome_variables() : My_SMS_WC_Template::customer_note_variables();
		?>
		<h3><?php echo esc_html( $meta['label'] ); ?></h3>
		<p class="description"><?php echo esc_html( $meta['description'] ); ?></p>
		<p>
			<label><input type="checkbox" name="<?php echo esc_attr( $option ); ?>[<?php echo esc_attr( $event ); ?>][enabled]" value="1" <?php checked( $config['enabled'] ); ?> /> <?php esc_html_e( 'Enabled', 'my-sms-gr' ); ?></label>
		</p>
		<?php
		self::render_message_fields(
			'my-sms-wc-msg-' . $event,
			array(
				'sms'   => $option . '[' . $event . '][message]',
				'viber' => $option . '[' . $event . '][viber_message]',
			),
			array(
				'sms'   => $config['message'],
				'viber' => $config['viber_message'],
			),
			3
		);
		?>
		<?php if ( ! empty( $languages ) ) : ?>
			<details class="my-sms-wc-translations">
				<summary>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of languages with a translation. */
							__( 'Translations (%d filled)', 'my-sms-gr' ),
							count( array_intersect_key( $config['translations'] + $config['viber_translations'], $languages ) )
						)
					);
					?>
				</summary>
				<?php foreach ( $languages as $code => $language_label ) : ?>
					<div class="my-sms-wc-translation">
						<strong><?php echo esc_html( $language_label . ' (' . $code . ')' ); ?></strong>
						<?php
						self::render_message_fields(
							'my-sms-wc-tr-' . $event . '-' . $code,
							array(
								'sms'   => $option . '[' . $event . '][translations][' . $code . ']',
								'viber' => $option . '[' . $event . '][viber_translations][' . $code . ']',
							),
							array(
								'sms'   => isset( $config['translations'][ $code ] ) ? $config['translations'][ $code ] : '',
								'viber' => isset( $config['viber_translations'][ $code ] ) ? $config['viber_translations'][ $code ] : '',
							),
							2,
							__( 'Empty: the main message is used.', 'my-sms-gr' )
						);
						?>
					</div>
				<?php endforeach; ?>
			</details>
		<?php endif; ?>
		<?php My_SMS_WC_Admin::chips( $vars ); ?>
		<?php
	}

	/**
	 * Render the admin notifications tab.
	 *
	 * @return void
	 */
	public static function render_admin() {
		$option   = My_SMS_WC_Settings::OPTION_ADMIN;
		$settings = My_SMS_WC_Settings::admin_settings();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'my_sms_wc_admin' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="my-sms-wc-recipients"><?php esc_html_e( 'Recipients', 'my-sms-gr' ); ?></label></th>
					<td>
						<textarea id="my-sms-wc-recipients" class="regular-text" rows="3" name="<?php echo esc_attr( $option ); ?>[recipients]"><?php echo esc_textarea( $settings['recipients'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Greek mobile numbers, one per line or separated by commas.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
			</table>
			<?php foreach ( My_SMS_WC_Admin_Notifications::events() as $event => $meta ) : ?>
				<?php $row = $settings['events'][ $event ]; ?>
				<h3><?php echo esc_html( $meta['label'] ); ?></h3>
				<p>
					<label><input type="checkbox" name="<?php echo esc_attr( $option ); ?>[events][<?php echo esc_attr( $event ); ?>][enabled]" value="1" <?php checked( ! empty( $row['enabled'] ) ); ?> /> <?php esc_html_e( 'Enabled', 'my-sms-gr' ); ?></label>
				</p>
				<?php
				self::render_message_fields(
					'my-sms-wc-admin-' . $event,
					array(
						'sms'   => $option . '[events][' . $event . '][message]',
						'viber' => $option . '[events][' . $event . '][viber_message]',
					),
					array(
						'sms'   => $row['message'],
						'viber' => $row['viber_message'],
					),
					2
				);
				?>
				<?php My_SMS_WC_Admin::chips( My_SMS_WC_Template::admin_variables( $event ) ); ?>
			<?php endforeach; ?>
			<?php submit_button(); ?>
		</form>
		<?php
	}
}
