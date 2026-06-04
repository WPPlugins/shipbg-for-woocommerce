<?php
/**
 * CarrierSettings file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\CarrierService;

/**
 * Carrier settings page for the ShipBG WooCommerce plugin.
 *
 * Provides the admin interface for configuring carrier accounts, including:
 * - A table listing all 7 supported carriers with their connection status.
 * - Configuration forms for entering carrier-specific credentials.
 * - Test connection functionality to verify credentials.
 * - AJAX handlers for save, test, and delete operations.
 *
 * Credentials are sent to the ShipBG API for secure storage;
 * only account UUIDs are stored locally in WordPress options.
 *
 * @since 1.0.0
 */
class CarrierSettings {

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private $carrier_service;

	/**
	 * Constructor.
	 *
	 * @param  CarrierService $carrier_service  Carrier service instance.
	 */
	public function __construct( CarrierService $carrier_service ) {
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Register hooks for AJAX handlers.
	 *
	 * @since 1.0.0
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue carrier settings page assets.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_carrier_settings_page( $hook_suffix ) ) {
			return;
		}

		$plugin_url = defined( 'SHIPBG_PLUGIN_URL' ) ? SHIPBG_PLUGIN_URL : plugin_dir_url( dirname( __DIR__ ) );
		$version    = defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0';

		wp_enqueue_style(
			'shipbg-admin-carrier-settings',
			$plugin_url . 'assets/css/admin/carrier-settings.css',
			array(),
			$version
		);

		wp_enqueue_script(
			'shipbg-rest-client',
			$plugin_url . 'assets/js/utils/rest-client.js',
			array( 'jquery' ),
			$version,
			true
		);

		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			array(
				'base_url'   => rest_url( 'shipbg/v1/' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		wp_enqueue_script(
			'shipbg-admin-carrier-settings',
			$plugin_url . 'assets/js/admin/carrier-settings.js',
			array( 'jquery', 'wc-enhanced-select', 'shipbg-rest-client' ),
			$version,
			true
		);

		wp_localize_script(
			'shipbg-admin-carrier-settings',
			'shipbgCarrierSettings',
			array(
				'i18n' => array(
					'saving'                        => __( 'Saving...', 'shipbg-for-woocommerce' ),
					'testing'                       => __( 'Testing...', 'shipbg-for-woocommerce' ),
					'saveConnect'                   => __( 'Save & Connect', 'shipbg-for-woocommerce' ),
					'testConnection'                => __( 'Test Connection', 'shipbg-for-woocommerce' ),
					'genericError'                  => __( 'An error occurred.', 'shipbg-for-woocommerce' ),
					'connectionFailed'              => __( 'Connection failed. Please try again.', 'shipbg-for-woocommerce' ),
					'connectionTestFailed'          => __( 'Connection test failed.', 'shipbg-for-woocommerce' ),
					'confirmDisconnectEnv'          => __( 'Are you sure you want to disconnect this environment? This will remove your saved credentials for this environment.', 'shipbg-for-woocommerce' ),
					'failedDisconnectCarrier'       => __( 'Failed to disconnect carrier.', 'shipbg-for-woocommerce' ),
					'failedUpdateCarrierStatus'     => __( 'Failed to update carrier status.', 'shipbg-for-woocommerce' ),
					'sendAsPrivatePerson'           => __( 'Send as private person', 'shipbg-for-woocommerce' ),
					'failedLoadSpeedyContracts'     => __( 'Failed to load Speedy contracts.', 'shipbg-for-woocommerce' ),
					'noServicesFound'               => __( 'No services found.', 'shipbg-for-woocommerce' ),
					'failedLoadSpeedyServices'      => __( 'Failed to load services.', 'shipbg-for-woocommerce' ),
					'searchHsCode'                  => __( '— Search HS code —', 'shipbg-for-woocommerce' ),
					'searchSpeedyOffice'            => __( 'Search for a Speedy office...', 'shipbg-for-woocommerce' ),
					'failedLoadOffice'              => __( 'Failed to load office.', 'shipbg-for-woocommerce' ),
					'noSenderOffice'                => __( '— No sender office (use address) —', 'shipbg-for-woocommerce' ),
					'failedLoadEcontOffices'        => __( 'Failed to load Econt offices.', 'shipbg-for-woocommerce' ),
					'select2Unavailable'            => __( 'Select2 is unavailable. Please reload the page.', 'shipbg-for-woocommerce' ),
					'none'                          => __( 'None', 'shipbg-for-woocommerce' ),
					'failedLoadEcontAgreements'     => __( 'Failed to load Econt agreements.', 'shipbg-for-woocommerce' ),
					'failedLoadSamedayPickupPoints' => __( 'Failed to load Sameday pickup points.', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Check if the current page is the carrier settings page.
	 *
	 * @param  string $hook_suffix Current admin page hook suffix.
	 * @return bool
	 */
	private function is_carrier_settings_page( string $hook_suffix ): bool {
		return 'woocommerce_page_wc-settings' === $hook_suffix;
	}

	/**
	 * Get the section slug for WooCommerce settings integration.
	 *
	 * @since 1.0.0
	 *
	 * @return string Section slug.
	 */
	public function get_section_slug(): string {
		return 'carriers';
	}

	/**
	 * Get the section title for WooCommerce settings integration.
	 *
	 * @since 1.0.0
	 *
	 * @return string Section title.
	 */
	public function get_section_title(): string {
		return __( 'Carriers', 'shipbg-for-woocommerce' );
	}

	/**
	 * Render the carrier settings section.
	 *
	 * Displays a table of all 7 carriers with their connection status,
	 * enable/disable toggles, and configure buttons. Each carrier has
	 * a collapsible configuration form for entering credentials.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		$carriers     = CarrierService::get_supported_carriers();
		$api_accounts = $this->get_api_accounts_map();

		$this->render_carrier_table( $carriers, $api_accounts, true );
	}

	/**
	 * Render a compact carrier table for use inside the setup wizard.
	 *
	 * Omits the page heading so it can be embedded in a wizard step.
	 *
	 * @since 1.0.0
	 */
	public function render_compact(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$carriers     = CarrierService::get_supported_carriers();
		$api_accounts = $this->get_api_accounts_map();

		$this->render_carrier_table( $carriers, $api_accounts, false );
	}

	/**
	 * Render the carrier table markup.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string>                              $carriers      Carrier slug => name.
	 * @param array<string, array<string, array<string, mixed>>> $api_accounts  Mapped accounts.
	 * @param bool                                               $show_heading  Whether to show the h2 heading.
	 */
	private function render_carrier_table( array $carriers, array $api_accounts, bool $show_heading ): void {

		?>
		<div class="shipbg-carrier-settings" id="shipbg-carrier-settings">
			<?php if ( $show_heading ) : ?>
				<h2><?php esc_html_e( 'Carrier Accounts', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Configure your shipping carrier accounts. Enter your credentials for each carrier you want to use.', 'shipbg-for-woocommerce' ); ?>
				</p>
			<?php endif; ?>

			<table class="wp-list-table widefat fixed striped shipbg-carriers-table">
				<thead>
					<tr>
						<th class="column-carrier" scope="col">
							<?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?>
						</th>
						<th class="column-status" scope="col">
							<?php esc_html_e( 'Status', 'shipbg-for-woocommerce' ); ?>
						</th>
						<th class="column-actions" scope="col">
							<?php esc_html_e( 'Actions', 'shipbg-for-woocommerce' ); ?>
						</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $carriers as $slug => $name ) { ?>
						<?php
						$is_unavailable    = CarrierService::is_carrier_unavailable( $slug );
						$unavailable_label = CarrierService::get_unavailable_label( $slug );
						$carrier_accounts  = $api_accounts[ $slug ] ?? array();
						$sandbox_account   = $carrier_accounts['sandbox'] ?? null;
						$prod_account      = $carrier_accounts['production'] ?? null;
						$supports_sandbox  = $this->carrier_service->carrier_supports_sandbox( $slug );
						$sandbox_connected = ! $is_unavailable && $supports_sandbox && ! empty( $sandbox_account ) && ! empty( $sandbox_account['has_credentials'] ) && ! empty( $sandbox_account['is_active'] );
						$prod_connected    = ! $is_unavailable && ! empty( $prod_account ) && ! empty( $prod_account['has_credentials'] ) && ! empty( $prod_account['is_active'] );
						$sandbox_badge     = $sandbox_connected ? 'shipbg-env-badge shipbg-status-connected' : 'shipbg-env-badge shipbg-status-not-configured';
						$prod_badge        = $prod_connected ? 'shipbg-env-badge shipbg-status-connected' : 'shipbg-env-badge shipbg-status-not-configured';
						$sandbox_dot       = $sandbox_connected ? '<span class="shipbg-badge-dot connected"></span>' : '<span class="shipbg-badge-dot"></span>';
						$prod_dot          = $prod_connected ? '<span class="shipbg-badge-dot connected"></span>' : '<span class="shipbg-badge-dot"></span>';
						?>
						<tr class="shipbg-carrier-row<?php echo $is_unavailable ? ' is-unavailable' : ''; ?>" data-carrier="<?php echo esc_attr( $slug ); ?>">
							<td class="column-carrier">
								<strong><?php echo esc_html( $name ); ?></strong>
								<?php if ( $is_unavailable ) { ?>
									<span class="shipbg-coming-soon-badge"><?php echo esc_html( $unavailable_label ); ?></span>
								<?php } ?>
							</td>
							<td class="column-status">
								<?php if ( $is_unavailable ) { ?>
									<span class="shipbg-env-badge shipbg-status-coming-soon"><?php echo esc_html( $unavailable_label ); ?></span>
								<?php } else { ?>
									<?php if ( $supports_sandbox ) { ?>
									<span class="<?php echo esc_attr( $sandbox_badge ); ?>">
										<?php esc_html_e( 'Sandbox', 'shipbg-for-woocommerce' ); ?>
										<?php echo wp_kses( $sandbox_dot, array( 'span' => array( 'class' => array() ) ) ); ?>
									</span>
									<?php } ?>
									<span class="<?php echo esc_attr( $prod_badge ); ?>">
										<?php esc_html_e( 'Production', 'shipbg-for-woocommerce' ); ?>
										<?php echo wp_kses( $prod_dot, array( 'span' => array( 'class' => array() ) ) ); ?>
									</span>
								<?php } ?>
							</td>
							<td class="column-actions">
								<button
									type="button"
									class="button shipbg-configure-carrier"
									data-carrier="<?php echo esc_attr( $slug ); ?>"
									<?php disabled( $is_unavailable ); ?>
								>
									<?php echo esc_html( $is_unavailable ? $unavailable_label : __( 'Configure', 'shipbg-for-woocommerce' ) ); ?>
								</button>
							</td>
						</tr>
						<?php if ( ! $is_unavailable ) { ?>
						<tr class="shipbg-carrier-config" data-carrier="<?php echo esc_attr( $slug ); ?>" style="display: none;">
							<td colspan="3">
								<?php $this->render_carrier_config_tabs( $slug, $name, $carrier_accounts ); ?>
							</td>
						</tr>
						<?php } ?>
					<?php } ?>
				</tbody>
			</table>

		</div>
		<?php
	}

	/**
	 * Render tabbed configuration for a carrier (Sandbox + Production).
	 *
	 * Creates a tab navigation with two panels (Sandbox and Production),
	 * each containing an independent set of credential fields and settings.
	 * Each tab maps to a separate carrier account (is_test=true vs is_test=false).
	 *
	 * @since 1.1.0
	 *
	 * @param  string                                   $slug             Carrier slug.
	 * @param  string                                   $name             Carrier display name.
	 * @param  array<string, array<string, mixed>|null> $carrier_accounts Map of env ('sandbox'/'production') to account data.
	 */
	private function render_carrier_config_tabs( string $slug, string $name, array $carrier_accounts ): void {
		$sandbox_account   = $carrier_accounts['sandbox'] ?? null;
		$prod_account      = $carrier_accounts['production'] ?? null;
		$sandbox_connected = ! empty( $sandbox_account ) && ! empty( $sandbox_account['has_credentials'] );
		$prod_connected    = ! empty( $prod_account ) && ! empty( $prod_account['has_credentials'] );
		$sandbox_tab_class = $sandbox_connected ? 'shipbg-tab-status connected' : 'shipbg-tab-status';
		$prod_tab_class    = $prod_connected ? 'shipbg-tab-status connected' : 'shipbg-tab-status';
		$supports_sandbox  = $this->carrier_service->carrier_supports_sandbox( $slug );

		?>
		<div class="shipbg-carrier-config-tabs" data-carrier="<?php echo esc_attr( $slug ); ?>">
			<h3>
				<?php
				printf(
					/* translators: %s: carrier name */
					esc_html__( 'Configure %s', 'shipbg-for-woocommerce' ),
					esc_html( $name )
				);
				?>
			</h3>

			<?php if ( $supports_sandbox ) { ?>
			<div class="shipbg-env-tabs">
				<button type="button" class="shipbg-env-tab active" data-env="sandbox">
					<?php esc_html_e( 'Sandbox', 'shipbg-for-woocommerce' ); ?>
					<span class="<?php echo esc_attr( $sandbox_tab_class ); ?>"></span>
				</button>
				<button type="button" class="shipbg-env-tab" data-env="production">
					<?php esc_html_e( 'Production', 'shipbg-for-woocommerce' ); ?>
					<span class="<?php echo esc_attr( $prod_tab_class ); ?>"></span>
				</button>
			</div>

				<?php
				$this->render_carrier_config_form( $slug, 'sandbox', $sandbox_account );
				$this->render_carrier_config_form( $slug, 'production', $prod_account );
			} else {
				$this->render_carrier_config_form( $slug, 'production', $prod_account, true );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render the configuration form for a specific carrier environment.
	 *
	 * Displays credential input fields appropriate for the carrier type,
	 * plus save button, test connection button, and environment status.
	 * Password/secret fields show masked placeholders when already configured.
	 * All element IDs are prefixed with the environment to avoid collisions
	 * when rendering both sandbox and production panels on the same page.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                    $slug         Carrier slug.
	 * @param  string                    $env          Environment: 'sandbox' or 'production'.
	 * @param  array<string, mixed>|null $api_account  API account data for pre-filling state.
	 * @param  bool                      $force_active Force this panel to render in the active state regardless of the environment.
	 */
	private function render_carrier_config_form( string $slug, string $env, ?array $api_account = null, bool $force_active = false ): void {
		$fields       = $this->carrier_service->get_credential_fields( $slug );
		$is_connected = ! empty( $api_account ) && ! empty( $api_account['has_credentials'] );
		$is_active    = ! empty( $api_account ) && ! empty( $api_account['is_active'] );
		$account_id   = $api_account['id'] ?? '';
		$is_test      = 'sandbox' === $env;
		$env_prefix   = $env . '-';
		$is_first_tab = $force_active || 'sandbox' === $env;
		$form_class   = $is_first_tab ? 'shipbg-carrier-config-form shipbg-env-panel active' : 'shipbg-carrier-config-form shipbg-env-panel';
		$status_class = $is_active ? 'shipbg-active-env-indicator' : 'shipbg-inactive-env-indicator';

		?>
		<div class="<?php echo esc_attr( $form_class ); ?>"
			data-carrier="<?php echo esc_attr( $slug ); ?>"
			data-env="<?php echo esc_attr( $env ); ?>"
			data-is-test="<?php echo esc_attr( $is_test ? '1' : '0' ); ?>"
			data-account-id="<?php echo esc_attr( $account_id ); ?>"
		>
			<?php if ( $is_connected ) { ?>
				<div class="<?php echo esc_attr( $status_class ); ?>">
					<?php if ( $is_active ) { ?>
						<span class="dashicons dashicons-yes-alt"></span>
						<?php
						printf(
							/* translators: %s: environment name (sandbox or production). */
							esc_html__( 'This %s environment is active', 'shipbg-for-woocommerce' ),
							esc_html( 'sandbox' === $env ? __( 'sandbox', 'shipbg-for-woocommerce' ) : __( 'production', 'shipbg-for-woocommerce' ) )
						);
						?>
					<?php } else { ?>
						<span class="dashicons dashicons-marker"></span>
						<?php
						printf(
							/* translators: %s: environment name (sandbox or production). */
							esc_html__( 'This %s environment is inactive', 'shipbg-for-woocommerce' ),
							esc_html( 'sandbox' === $env ? __( 'sandbox', 'shipbg-for-woocommerce' ) : __( 'production', 'shipbg-for-woocommerce' ) )
						);
						?>
						&mdash;
						<label class="shipbg-toggle" style="margin-left: 8px;">
							<input
								type="checkbox"
								class="shipbg-carrier-toggle"
								data-carrier="<?php echo esc_attr( $slug ); ?>"
							/>
							<span class="shipbg-toggle-slider"></span>
						</label>
						<?php esc_html_e( 'Enable', 'shipbg-for-woocommerce' ); ?>
					<?php } ?>
					<?php if ( $is_active ) { ?>
						<label class="shipbg-toggle" style="margin-left: auto;">
							<input
								type="checkbox"
								class="shipbg-carrier-toggle"
								data-carrier="<?php echo esc_attr( $slug ); ?>"
								checked
							/>
							<span class="shipbg-toggle-slider"></span>
						</label>
					<?php } ?>
				</div>
			<?php } ?>

			<table class="form-table">
				<tbody>
				<?php
				foreach ( $fields as $field_key => $field ) {
					$input_type = $field['type'] ?? 'text';
					if ( ! in_array( $input_type, array( 'text', 'password', 'number', 'select' ), true ) ) {
						continue;
					}
					if ( ! empty( $field['dynamic_source'] ) && ! empty( $field['settings_field'] ) ) {
						continue;
					}
					$placeholder = '';
					$field_value = '';
					$saved_value = '';
					if ( $is_connected ) {
						$placeholder = 'password' === $input_type ? '••••••••' : __( '(already saved)', 'shipbg-for-woocommerce' );

						if ( isset( $api_account['sender_config'] ) && is_array( $api_account['sender_config'] ) && array_key_exists( $field_key, $api_account['sender_config'] ) ) {
							$saved_value = (string) $api_account['sender_config'][ $field_key ];
						}
						if ( ! empty( $field['preserve_saved_value'] ) && '' !== $saved_value ) {
							$field_value = $saved_value;
							$placeholder = '';
						}
					}
					$dynamic_source = isset( $field['dynamic_source'] ) ? (string) $field['dynamic_source'] : '';
					$field_id       = 'shipbg-' . $env_prefix . $slug . '-' . $field_key;
					?>
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( $field_id ); ?>">
								<?php echo esc_html( $field['label'] ); ?>
							</label>
						</th>
						<td>
							<?php if ( 'select' === $input_type ) : ?>
								<select
									id="<?php echo esc_attr( $field_id ); ?>"
									class="regular-text shipbg-credential-field<?php echo $dynamic_source ? ' shipbg-dynamic-select' : ''; ?>"
									data-field="<?php echo esc_attr( $field_key ); ?>"
									data-shipbg-saved-value="<?php echo esc_attr( $saved_value ); ?>"
									<?php
									if ( $dynamic_source ) :
										?>
										data-shipbg-dynamic-source="<?php echo esc_attr( $dynamic_source ); ?>"<?php endif; ?>
								>
									<?php
									$static_options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
									$default_value  = isset( $field['default'] ) ? (string) $field['default'] : '';
									$selected_value = '' !== $saved_value ? $saved_value : $default_value;
									?>
								<option value=""><?php esc_html_e( '— Select —', 'shipbg-for-woocommerce' ); ?></option>
									<?php if ( ! empty( $static_options ) ) : ?>
										<?php foreach ( $static_options as $opt_value => $opt_label ) : ?>
											<option value="<?php echo esc_attr( (string) $opt_value ); ?>"<?php echo (string) $opt_value === $selected_value ? ' selected' : ''; ?>>
												<?php echo esc_html( (string) $opt_label ); ?>
											</option>
										<?php endforeach; ?>
									<?php elseif ( '' !== $saved_value ) : ?>
										<option value="<?php echo esc_attr( $saved_value ); ?>" selected><?php echo esc_html( $saved_value ); ?></option>
									<?php endif; ?>
								</select>
							<?php else : ?>
								<input
									type="<?php echo esc_attr( $input_type ); ?>"
									id="<?php echo esc_attr( $field_id ); ?>"
									class="regular-text shipbg-credential-field"
									data-field="<?php echo esc_attr( $field_key ); ?>"
									placeholder="<?php echo esc_attr( $placeholder ); ?>"
									<?php
									if ( '' !== $field_value ) {
										?>
										value="<?php echo esc_attr( $field_value ); ?>"
									<?php } ?>
									<?php
									if ( ! empty( $field['required'] ) ) {
										?>
										required
									<?php } ?>
									<?php
									if ( isset( $field['min'] ) ) {
										?>
										min="<?php echo esc_attr( (string) $field['min'] ); ?>"
									<?php } ?>
									<?php
									if ( isset( $field['step'] ) ) {
										?>
										step="<?php echo esc_attr( (string) $field['step'] ); ?>"
									<?php } ?>
									autocomplete="off"
								/>
							<?php endif; ?>
							<?php
							if ( ! empty( $field['description'] ) ) {
								?>
								<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
							<?php } ?>
						</td>
					</tr>
				<?php } ?>
				</tbody>
			</table>

			<?php if ( 'postone' === $slug && $is_connected ) { ?>
				<?php
				$raw_enabled = $api_account['sender_config']['enabled_products'] ?? null;
				if ( is_array( $raw_enabled ) && ! empty( $raw_enabled ) ) {
					$enabled_products = array_map( 'strtoupper', $raw_enabled );
				} elseif ( is_string( $raw_enabled ) && '' !== $raw_enabled ) {
					$enabled_products = array_map( 'strtoupper', array_map( 'trim', explode( ',', $raw_enabled ) ) );
				} else {
					$enabled_products = array();
				}
				$stored_enabled_products = implode( ',', $enabled_products );
				$products_list_id        = 'shipbg-' . $env_prefix . 'postone-products-list';
				$products_hidden_id      = 'shipbg-' . $env_prefix . 'postone-enabled-products';
				?>
				<div class="shipbg-postone-product-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
					<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'PostOne Services', 'shipbg-for-woocommerce' ); ?></h4>
					<p class="description" style="margin: 0 0 8px;">
						<?php esc_html_e( 'Loaded live from PostOne. Each enabled service will appear as a separate shipping option at checkout.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<div id="<?php echo esc_attr( $products_list_id ); ?>" class="shipbg-postone-products-list">
						<em><?php esc_html_e( 'Loading…', 'shipbg-for-woocommerce' ); ?></em>
					</div>
					<p class="shipbg-postone-products-error" style="display:none;color:#b32d2e;margin:6px 0 0;"></p>
					<input
						type="hidden"
						class="shipbg-credential-field"
						data-field="enabled_products"
						id="<?php echo esc_attr( $products_hidden_id ); ?>"
						value="<?php echo esc_attr( $stored_enabled_products ); ?>"
					/>
				</div>
			<?php } ?>

			<?php if ( 'postone' === $slug && $is_connected ) { ?>
				<?php
				$postone_defaults = isset( $api_account['settings']['postone_defaults'] ) && is_array( $api_account['settings']['postone_defaults'] )
					? $api_account['settings']['postone_defaults']
					: array();
				?>
				<?php $this->render_carrier_defaults( 'postone', $env_prefix, $postone_defaults, $is_connected ); ?>
			<?php } ?>

			<?php if ( 'boxnow' === $slug && $is_connected ) { ?>
				<?php
				$boxnow_defaults = isset( $api_account['settings']['boxnow_defaults'] ) && is_array( $api_account['settings']['boxnow_defaults'] )
					? $api_account['settings']['boxnow_defaults']
					: array();
				?>
				<?php $this->render_carrier_defaults( 'boxnow', $env_prefix, $boxnow_defaults, $is_connected ); ?>
			<?php } ?>

			<?php if ( 'speedy' === $slug && $is_connected ) { ?>
				<?php
				$stored_client_id   = $api_account['sender_config']['client_id'] ?? '';
				$stored_sender_type = $api_account['sender_config']['sender_type'] ?? 'private_person';
				?>
				<div class="shipbg-speedy-contract-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
					<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'Sender Account', 'shipbg-for-woocommerce' ); ?></h4>
					<p class="description" style="margin: 0 0 8px;">
						<?php esc_html_e( 'Select which Speedy contract to use as the sender, or send as a private person.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<select
						id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-sender-contract"
						class="shipbg-credential-field shipbg-speedy-sender-contract"
						data-field="sender_contract"
						style="min-width: 300px;"
					>
						<option value=""><?php esc_html_e( '— Loading contracts… —', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<input
						type="hidden"
						class="shipbg-credential-field"
						data-field="client_id"
						id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-client-id"
						value="<?php echo esc_attr( $stored_client_id ); ?>"
					/>
					<input
						type="hidden"
						class="shipbg-credential-field"
						data-field="sender_type"
						id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-sender-type"
						value="<?php echo esc_attr( $stored_sender_type ); ?>"
					/>
					<p class="shipbg-speedy-contracts-error description" style="color:#a00; display:none;"></p>
				</div>

			<?php } ?>

			<?php if ( 'speedy' === $slug && $is_connected ) { ?>
				<?php
				$raw_enabled_services = $api_account['sender_config']['enabled_services'] ?? null;
				if ( is_array( $raw_enabled_services ) && ! empty( $raw_enabled_services ) ) {
					$enabled_services = array_map( 'intval', $raw_enabled_services );
				} elseif ( is_string( $raw_enabled_services ) && '' !== $raw_enabled_services ) {
					$enabled_services = array_map( 'intval', array_map( 'trim', explode( ',', $raw_enabled_services ) ) );
				} else {
					$enabled_services = array();
				}
				$stored_enabled_services = implode( ',', $enabled_services );
				?>
				<div class="shipbg-speedy-service-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
					<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'Speedy Services', 'shipbg-for-woocommerce' ); ?></h4>
					<p class="description" style="margin: 0 0 8px;">
						<?php esc_html_e( 'Select which Speedy services are allowed for rate calculation. Only checked services will be used when calculating shipping cost — the cheapest applicable rate is shown at checkout.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<div id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-services-list">
						<em><?php esc_html_e( 'Loading services…', 'shipbg-for-woocommerce' ); ?></em>
					</div>
					<p class="shipbg-speedy-services-error description" style="color:#a00; display:none;"></p>
					<input
						type="hidden"
						class="shipbg-credential-field"
						data-field="enabled_services"
						id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-enabled-services"
						value="<?php echo esc_attr( $stored_enabled_services ); ?>"
					/>
				</div>

			<?php } ?>

			<?php if ( 'speedy' === $slug && $is_connected ) { ?>
				<?php
				$speedy_defaults = isset( $api_account['settings']['speedy_defaults'] ) && is_array( $api_account['settings']['speedy_defaults'] )
					? $api_account['settings']['speedy_defaults']
					: array();
				?>
				<?php $this->render_carrier_defaults( 'speedy', $env_prefix, $speedy_defaults, $is_connected ); ?>
			<?php } ?>

			<?php if ( 'sameday' === $slug && $is_connected ) { ?>
				<?php
				$sameday_sender_config = isset( $api_account['sender_config'] ) && is_array( $api_account['sender_config'] )
					? $api_account['sender_config']
					: array();
				$sameday_stored_pickup = isset( $sameday_sender_config['pickup_point_id'] ) ? (string) $sameday_sender_config['pickup_point_id'] : '';
				?>
				<div class="shipbg-sameday-pickup-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
					<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'Pickup Point (Warehouse)', 'shipbg-for-woocommerce' ); ?></h4>
					<p class="description" style="margin: 0 0 8px;">
						<?php esc_html_e( 'Loaded live from Sameday. Pick the merchant warehouse where parcels are collected.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<select
						id="shipbg-<?php echo esc_attr( $env_prefix ); ?>sameday-pickup-point"
						class="shipbg-setting-field shipbg-dynamic-select"
						data-setting="pickup_point_id"
						data-shipbg-dynamic-source="pickup_points"
						data-shipbg-saved-value="<?php echo esc_attr( $sameday_stored_pickup ); ?>"
						style="min-width: 300px;"
					>
						<option value=""><?php esc_html_e( '— Loading pickup points… —', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<p class="shipbg-sameday-pickup-error description" style="color:#a00; display:none;"></p>
				</div>
			<?php } ?>

			<?php if ( 'econt' === $slug && $is_connected ) { ?>
				<?php
				$econt_defaults = isset( $api_account['settings']['econt_defaults'] ) && is_array( $api_account['settings']['econt_defaults'] )
					? $api_account['settings']['econt_defaults']
					: array();
				?>
				<?php $this->render_carrier_defaults( 'econt', $env_prefix, $econt_defaults, $is_connected ); ?>
			<?php } ?>

		<?php
		$delivery_methods = CarrierService::get_carrier_delivery_methods( $slug );
		if ( ! empty( $delivery_methods ) && $is_connected ) {
			$raw_allowed = $api_account['settings']['allowed_delivery_methods'] ?? null;
			// null means all enabled (backward compatible).
			$allowed_methods = is_array( $raw_allowed ) ? $raw_allowed : array_keys( $delivery_methods );
			$stored_allowed  = implode( ',', $allowed_methods );
			?>
			<div class="shipbg-delivery-methods-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
				<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'Delivery Methods', 'shipbg-for-woocommerce' ); ?></h4>
				<p class="description" style="margin: 0 0 8px;">
					<?php esc_html_e( 'Select which delivery options appear at checkout for this carrier. Unchecking all methods disables this carrier in rate calculations.', 'shipbg-for-woocommerce' ); ?>
				</p>
				<?php foreach ( $delivery_methods as $method_key => $method_label ) { ?>
				<label style="display: block; margin: 0 0 4px;">
					<input
						type="checkbox"
						class="shipbg-delivery-method-checkbox"
						value="<?php echo esc_attr( $method_key ); ?>"
						<?php checked( in_array( $method_key, $allowed_methods, true ) ); ?>
					/>
					<?php echo esc_html( $method_label ); ?>
				</label>
				<?php } ?>
				<input
					type="hidden"
					class="shipbg-setting-field"
					data-setting="allowed_delivery_methods"
					id="shipbg-<?php echo esc_attr( $env_prefix ); ?><?php echo esc_attr( $slug ); ?>-allowed-delivery-methods"
					value="<?php echo esc_attr( $stored_allowed ); ?>"
				/>
			</div>
		<?php } ?>

		<?php
		if ( $is_connected ) {
			$raw_excluded    = $api_account['settings']['excluded_countries'] ?? null;
			$stored_excluded = is_array( $raw_excluded ) ? implode( ',', $raw_excluded ) : '';
			?>
			<div style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
				<h4 style="margin: 0 0 8px;"><?php esc_html_e( 'Excluded Countries', 'shipbg-for-woocommerce' ); ?></h4>
				<p class="description" style="margin: 0 0 8px;">
					<?php esc_html_e( 'Comma-separated ISO country codes (e.g. BG,RO). This carrier will be excluded from calculations for these destinations.', 'shipbg-for-woocommerce' ); ?>
				</p>
				<input
					type="text"
					class="regular-text shipbg-setting-field"
					data-setting="excluded_countries"
					placeholder="BG,RO"
					value="<?php echo esc_attr( $stored_excluded ); ?>"
				/>
			</div>
		<?php } ?>

		<div class="shipbg-form-actions">
			<button
				type="button"
				class="button button-primary shipbg-save-carrier"
				data-carrier="<?php echo esc_attr( $slug ); ?>"
			>
				<?php esc_html_e( 'Save & Connect', 'shipbg-for-woocommerce' ); ?>
			</button>
				<button
					type="button"
					class="button shipbg-test-carrier"
					data-carrier="<?php echo esc_attr( $slug ); ?>"
				>
					<?php esc_html_e( 'Test Connection', 'shipbg-for-woocommerce' ); ?>
				</button>
				<?php if ( $is_connected ) { ?>
					<button
						type="button"
						class="button shipbg-delete-carrier"
						style="color: #a00; border-color: #a00; margin-left: auto;"
					>
						<?php esc_html_e( 'Disconnect', 'shipbg-for-woocommerce' ); ?>
					</button>
				<?php } ?>
			</div>

			<div class="shipbg-test-result"></div>
		</div>
		<?php
	}

	/**
	 * Render carrier-specific default settings.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix (e.g. "sandbox_").
	 * @param array  $defaults     Saved default values.
	 * @param bool   $is_connected Whether the carrier account is connected.
	 * @return void
	 */
	private function render_carrier_defaults( string $slug, string $env_prefix, array $defaults, bool $is_connected ): void {
		if ( ! $is_connected ) {
			return;
		}

		$fields = CarrierFieldRegistry::get_fields( $slug );
		if ( empty( $fields ) ) {
			return;
		}

		$meta = $this->get_carrier_defaults_meta( $slug );
		if ( empty( $meta ) ) {
			return;
		}

		$table_fields   = array();
		$outside_fields = array();

		foreach ( $fields as $field ) {
			if ( $this->is_table_field( $field ) ) {
				$table_fields[] = $field;
			} else {
				$outside_fields[] = $field;
			}
		}

		?>
		<div class="<?php echo esc_attr( $meta['wrapper_class'] ); ?>" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( $meta['title'] ); ?></h4>
			<p class="description" style="margin: 0 0 12px;"><?php echo esc_html( $meta['description'] ); ?></p>

			<?php if ( ! empty( $table_fields ) ) { ?>
				<table class="form-table"<?php echo '' !== $meta['table_style'] ? ' style="' . esc_attr( $meta['table_style'] ) . '"' : ''; ?>>
					<tbody>
						<?php foreach ( $table_fields as $field ) { ?>
							<?php $this->render_field( $slug, $env_prefix, $defaults, $field ); ?>
						<?php } ?>
					</tbody>
				</table>
			<?php } ?>

			<?php foreach ( $outside_fields as $field ) { ?>
				<?php $this->render_field( $slug, $env_prefix, $defaults, $field ); ?>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Determine whether a field should be rendered inside a table row.
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @return bool True if the field belongs in a table layout.
	 */
	private function is_table_field( array $field ): bool {
		$type = $field['type'] ?? '';

		if ( 'conditional_group' === $type ) {
			return true;
		}

		if ( in_array( $type, array( 'select', 'text', 'checkbox' ), true ) ) {
			return empty( $field['wrapper_class'] );
		}

		return false;
	}

	/**
	 * Dispatch a field to the correct renderer based on its type.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$type = $field['type'] ?? 'text';

		switch ( $type ) {
			case 'text':
				$this->render_text_field( $slug, $env_prefix, $defaults, $field );
				return;
			case 'select':
				$this->render_select_field( $slug, $env_prefix, $defaults, $field );
				return;
			case 'checkbox':
				$this->render_checkbox_field( $slug, $env_prefix, $defaults, $field );
				return;
			case 'office_search':
				$this->render_office_search_field( $slug, $env_prefix, $defaults, $field );
				return;
			case 'agreement_search':
				$this->render_agreement_search_field( $slug, $env_prefix, $defaults, $field );
				return;
			case 'conditional_group':
				$this->render_conditional_group_field( $slug, $env_prefix, $defaults, $field );
				return;
		}
	}

	/**
	 * Render a text input field.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_text_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$key         = $field['key'];
		$value       = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : (string) ( $field['default'] ?? '' );
		$id_suffix   = $field['id_suffix'] ?? str_replace( '_', '-', $key );
		$input_id    = 'shipbg-' . $env_prefix . $slug . '-' . $id_suffix;
		$input_class = $field['input_class'] ?? 'regular-text shipbg-setting-field';
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
			</th>
			<td>
				<input
					type="text"
					id="<?php echo esc_attr( $input_id ); ?>"
					class="<?php echo esc_attr( $input_class ); ?>"
					data-setting="<?php echo esc_attr( $key ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					<?php echo isset( $field['placeholder'] ) ? 'placeholder="' . esc_attr( $field['placeholder'] ) . '"' : ''; ?>
					<?php echo isset( $field['maxlength'] ) ? 'maxlength="' . esc_attr( (string) $field['maxlength'] ) . '"' : ''; ?>
				/>
				<?php if ( ! empty( $field['description'] ) ) { ?>
					<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render a select dropdown field.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_select_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$key         = $field['key'];
		$value       = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : (string) ( $field['default'] ?? '' );
		$id_suffix   = $field['id_suffix'] ?? str_replace( '_', '-', $key );
		$input_id    = 'shipbg-' . $env_prefix . $slug . '-' . $id_suffix;
		$input_class = $field['input_class'] ?? 'shipbg-setting-field';
		$input_style = $field['input_style'] ?? '';
		$options     = $field['options'] ?? array();

		if ( ! empty( $field['wrapper_class'] ) ) {
			?>
			<div class="<?php echo esc_attr( $field['wrapper_class'] ); ?>" style="margin-bottom: 8px;">
				<label for="<?php echo esc_attr( $input_id ); ?>" style="display: block; margin-bottom: 4px; font-weight: 600;"><?php echo esc_html( $field['label'] ); ?></label>
				<select id="<?php echo esc_attr( $input_id ); ?>" class="<?php echo esc_attr( $input_class ); ?>" data-setting="<?php echo esc_attr( $key ); ?>"<?php echo '' !== $input_style ? ' style="' . esc_attr( $input_style ) . '"' : ''; ?>>
					<?php foreach ( $options as $option_value => $option_label ) { ?>
						<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( $value, (string) $option_value ); ?>><?php echo esc_html( $option_label ); ?></option>
					<?php } ?>
				</select>
			</div>
			<?php
			return;
		}
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
			</th>
			<td>
				<select id="<?php echo esc_attr( $input_id ); ?>" class="<?php echo esc_attr( $input_class ); ?>" data-setting="<?php echo esc_attr( $key ); ?>"<?php echo '' !== $input_style ? ' style="' . esc_attr( $input_style ) . '"' : ''; ?>>
					<?php
					if ( ! empty( $field['preserve_saved_value'] ) && '' !== $value ) {
						?>
						<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value ); ?></option>
						<?php
					}
					?>
					<?php foreach ( $options as $option_value => $option_label ) { ?>
						<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( $value, (string) $option_value ); ?>><?php echo esc_html( $option_label ); ?></option>
					<?php } ?>
				</select>
				<?php if ( ! empty( $field['description'] ) ) { ?>
					<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render a checkbox field.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_checkbox_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$key       = $field['key'];
		$value     = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : (string) ( $field['default'] ?? '0' );
		$id_suffix = $field['id_suffix'] ?? str_replace( '_', '-', $key );
		$input_id  = 'shipbg-' . $env_prefix . $slug . '-' . $id_suffix;
		?>
		<tr>
			<th scope="row">
				<?php echo esc_html( $field['label'] ); ?>
			</th>
			<td>
				<label>
					<input
						type="checkbox"
						id="<?php echo esc_attr( $input_id ); ?>"
						class="shipbg-setting-field"
						data-setting="<?php echo esc_attr( $key ); ?>"
						value="1"
						<?php checked( '1', $value ); ?>
					/>
					<?php echo esc_html( $field['label_inline'] ?? '' ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render an office/pickup-point search field.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_office_search_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$key          = $field['key'];
		$id_suffix    = $field['id_suffix'] ?? str_replace( '_', '-', $key );
		$select_id    = 'shipbg-' . $env_prefix . $slug . '-' . $id_suffix;
		$search_style = $field['search_style'] ?? '';
		$search_class = $field['search_class'] ?? '';
		$error_class  = $field['error_class'] ?? '';
		$saved_value  = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : '';

		if ( ! empty( $field['panel_title'] ) ) {
			?>
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( $field['panel_title'] ); ?></h4>
			<p class="description" style="margin: 0 0 8px;"><?php echo esc_html( $field['panel_description'] ?? '' ); ?></p>
			<?php
		}

		if ( ! empty( $field['hidden_key'] ) ) {
			$hidden_key       = $field['hidden_key'];
			$hidden_id_suffix = $field['hidden_id_suffix'] ?? str_replace( '_', '-', $hidden_key );
			$hidden_id        = 'shipbg-' . $env_prefix . $slug . '-' . $hidden_id_suffix;
			$hidden_value     = isset( $defaults[ $hidden_key ] ) ? (string) $defaults[ $hidden_key ] : '';
			?>
			<select id="<?php echo esc_attr( $select_id ); ?>" class="<?php echo esc_attr( $search_class ); ?>"<?php echo '' !== $search_style ? ' style="' . esc_attr( $search_style ) . '"' : ''; ?>></select>
			<input
				type="hidden"
				id="<?php echo esc_attr( $hidden_id ); ?>"
				class="shipbg-setting-field"
				data-setting="<?php echo esc_attr( $hidden_key ); ?>"
				value="<?php echo esc_attr( $hidden_value ); ?>"
			/>
			<?php if ( '' !== $error_class ) { ?>
				<p class="<?php echo esc_attr( $error_class ); ?> description" style="color:#a00; display:none;"></p>
			<?php } ?>
			<?php
			return;
		}
		?>
		<th scope="row">
			<label for="<?php echo esc_attr( $select_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
		</th>
		<td>
			<select
				id="<?php echo esc_attr( $select_id ); ?>"
				class="shipbg-setting-field <?php echo esc_attr( $search_class ); ?>"
				data-setting="<?php echo esc_attr( $key ); ?>"
				data-selected-office="<?php echo esc_attr( $saved_value ); ?>"
				<?php echo '' !== $search_style ? 'style="' . esc_attr( $search_style ) . '"' : ''; ?>
			></select>
			<?php if ( ! empty( $field['description'] ) ) { ?>
				<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
			<?php } ?>
			<?php if ( '' !== $error_class ) { ?>
				<p class="<?php echo esc_attr( $error_class ); ?> description" style="color:#a00; display:none;"></p>
			<?php } ?>
		</td>
		<?php
	}

	/**
	 * Render an agreement search field.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_agreement_search_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$id_suffix        = $field['id_suffix'] ?? 'cod-agreement';
		$select_id        = 'shipbg-' . $env_prefix . $slug . '-' . $id_suffix;
		$hidden_key       = $field['hidden_key'];
		$hidden_id_suffix = $field['hidden_id_suffix'] ?? str_replace( '_', '-', $hidden_key );
		$hidden_id        = 'shipbg-' . $env_prefix . $slug . '-' . $hidden_id_suffix;
		$search_style     = $field['search_style'] ?? '';
		$hidden_value     = isset( $defaults[ $hidden_key ] ) ? (string) $defaults[ $hidden_key ] : '';
		?>
		<div class="shipbg-econt-agreement-selector" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( $field['panel_title'] ); ?></h4>
			<p class="description" style="margin: 0 0 8px;"><?php echo esc_html( $field['panel_description'] ); ?></p>
			<select id="<?php echo esc_attr( $select_id ); ?>" class="<?php echo esc_attr( $field['search_class'] ); ?>"<?php echo '' !== $search_style ? ' style="' . esc_attr( $search_style ) . '"' : ''; ?>>
				<option value=""><?php esc_html_e( '— Loading agreements… —', 'shipbg-for-woocommerce' ); ?></option>
			</select>
			<input
				type="hidden"
				id="<?php echo esc_attr( $hidden_id ); ?>"
				class="shipbg-setting-field"
				data-setting="<?php echo esc_attr( $hidden_key ); ?>"
				value="<?php echo esc_attr( $hidden_value ); ?>"
			/>
			<p class="<?php echo esc_attr( $field['error_class'] ); ?> description" style="color:#a00; display:none;"></p>
		</div>
		<?php
	}

	/**
	 * Render a group of fields whose visibility depends on another setting.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix.
	 * @param array  $defaults     Saved default values.
	 * @param array  $field        Field definition.
	 * @return void
	 */
	private function render_conditional_group_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$depends_on    = $field['depends_on'] ?? '';
		$depends_value = isset( $defaults[ $depends_on ] ) ? (string) $defaults[ $depends_on ] : '';
		$show_when     = isset( $field['show_when'] ) ? (string) $field['show_when'] : null;
		$show_when_not = isset( $field['show_when_not'] ) ? (string) $field['show_when_not'] : null;
		$container_id  = $field['container_id'] ?? '';
		$container     = 'shipbg-' . $env_prefix . $slug . '-' . $container_id;

		if ( ! empty( $field['container_class'] ) ) {
			$style = $field['container_style'] ?? '';
			if ( null !== $show_when && $depends_value !== $show_when ) {
				$style .= ( '' !== $style ? ' ' : '' ) . 'display:none;';
			}
			?>
			<tr id="<?php echo esc_attr( $container ); ?>"<?php echo null !== $show_when && $depends_value !== $show_when ? ' style="display:none;"' : ''; ?>>
				<td colspan="2" style="padding: 0;">
					<div class="<?php echo esc_attr( $field['container_class'] ); ?>"<?php echo '' !== ( $field['container_style'] ?? '' ) ? ' style="' . esc_attr( $field['container_style'] ) . '"' : ''; ?>>
						<?php foreach ( $field['children'] as $child ) { ?>
							<?php $this->render_field( $slug, $env_prefix, $defaults, $child ); ?>
						<?php } ?>
					</div>
				</td>
			</tr>
			<?php
			return;
		}

		if ( false !== strpos( $container_id, 'obp-sub-fields' ) ) {
			?>
			<tr>
				<td colspan="2" style="padding: 0;">
					<div id="<?php echo esc_attr( $container ); ?>" style="<?php echo esc_attr( $field['container_style'] ?? 'display: none; padding: 0 12px;' ); ?>">
						<table class="form-table" style="margin: 0;">
							<tbody>
								<?php foreach ( $field['children'] as $child ) { ?>
									<?php $this->render_field( $slug, $env_prefix, $defaults, $child ); ?>
								<?php } ?>
							</tbody>
						</table>
					</div>
				</td>
			</tr>
			<?php
			return;
		}

		$style = '';
		if ( null !== $show_when && $depends_value !== $show_when ) {
			$style = 'display:none;';
		}
		if ( null !== $show_when_not && $depends_value === $show_when_not ) {
			$style = 'display:none;';
		}
		?>
		<tr id="<?php echo esc_attr( $container ); ?>"<?php echo '' !== $style ? ' style="' . esc_attr( $style ) . '"' : ''; ?>>
			<?php foreach ( $field['children'] as $child ) { ?>
				<?php $this->render_field( $slug, $env_prefix, $defaults, $child ); ?>
			<?php } ?>
		</tr>
		<?php
	}

	/**
	 * Get the UI metadata for a carrier's default-settings panel.
	 *
	 * @param string $slug Carrier slug.
	 * @return array<string, string> Title, description, and optional table CSS.
	 */
	private function get_carrier_defaults_meta( string $slug ): array {
		switch ( $slug ) {
			case 'boxnow':
				return array(
					'wrapper_class' => 'shipbg-boxnow-defaults',
					'title'         => __( 'BoxNow Settings', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Configure BoxNow-specific options for this account.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'postone':
				return array(
					'wrapper_class' => 'shipbg-postone-defaults',
					'title'         => __( 'PostOne Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default values applied to all PostOne shipments. Can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'speedy':
				return array(
					'wrapper_class' => 'shipbg-speedy-defaults',
					'title'         => __( 'Speedy Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default values applied to all Speedy shipments. Can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'econt':
				return array(
					'wrapper_class' => 'shipbg-econt-defaults',
					'title'         => __( 'Econt Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Econt shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => '',
				);
			default:
				return array();
		}
	}

	/**
	 * Get a map of carrier slug to API account data, keyed by environment.
	 *
	 * Fetches all carrier accounts from the API and indexes them by
	 * carrier slug and environment (sandbox/production) for quick lookup.
	 * A merchant can have up to two accounts per carrier: one sandbox
	 * (is_test=true) and one production (is_test=false).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, array<string, mixed>>> Map of carrier slug to environment to account data.
	 */
	private function get_api_accounts_map(): array {
		try {
			$accounts = $this->carrier_service->list_accounts();
		} catch ( ApiException ) {
			return array();
		}

		$map = array();

		foreach ( $accounts as $account ) {
			if ( isset( $account['carrier'] ) ) {
				$env = ! empty( $account['is_test'] ) ? 'sandbox' : 'production';

				if ( ! isset( $map[ $account['carrier'] ] ) ) {
					$map[ $account['carrier'] ] = array();
				}

				$map[ $account['carrier'] ][ $env ] = $account;
			}
		}

		return $map;
	}
}
