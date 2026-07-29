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
use ShipBG\WooCommerce\Services\CarrierSetupRequirements;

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
					'selectSpeedySenderContract'    => __( '— Select sender contract —', 'shipbg-for-woocommerce' ),
					'sendAsPrivatePerson'           => __( 'Send as private person', 'shipbg-for-woocommerce' ),
					'failedLoadSpeedyContracts'     => __( 'Failed to load Speedy contracts.', 'shipbg-for-woocommerce' ),
					'noServicesFound'               => __( 'No services found.', 'shipbg-for-woocommerce' ),
					'failedLoadSpeedyServices'      => __( 'Failed to load services.', 'shipbg-for-woocommerce' ),
					'searchHsCode'                  => __( '— Search HS code —', 'shipbg-for-woocommerce' ),
					'searchSpeedyOffice'            => __( 'Search for a Speedy office...', 'shipbg-for-woocommerce' ),
					'failedLoadOffice'              => __( 'Failed to load office.', 'shipbg-for-woocommerce' ),
					'noSenderOffice'                => __( 'Select an office…', 'shipbg-for-woocommerce' ),
					'failedLoadEcontOffices'        => __( 'Failed to load Econt offices.', 'shipbg-for-woocommerce' ),
					'select2Unavailable'            => __( 'Select2 is unavailable. Please reload the page.', 'shipbg-for-woocommerce' ),
					'none'                          => __( 'None', 'shipbg-for-woocommerce' ),
					'failedLoadEcontAgreements'     => __( 'Failed to load Econt agreements.', 'shipbg-for-woocommerce' ),
					'failedLoadSamedayPickupPoints' => __( 'Failed to load Sameday pickup points.', 'shipbg-for-woocommerce' ),
					'selectCarrierProduct'          => __( 'Select at least one carrier service offered by your contract.', 'shipbg-for-woocommerce' ),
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
		$fields        = $this->carrier_service->get_credential_fields( $slug );
		$is_connected  = ! empty( $api_account ) && ! empty( $api_account['has_credentials'] );
		$is_active     = ! empty( $api_account ) && ! empty( $api_account['is_active'] );
		$account_id    = (string) ( $api_account['id'] ?? '' );
		$is_test       = 'sandbox' === $env;
		$env_prefix    = $env . '-';
		$is_first_tab  = $force_active || 'sandbox' === $env;
		$form_class    = $is_first_tab ? 'shipbg-carrier-config-form shipbg-env-panel active' : 'shipbg-carrier-config-form shipbg-env-panel';
		$status_class  = $is_active ? 'shipbg-active-env-indicator' : 'shipbg-inactive-env-indicator';
		$sender        = isset( $api_account['settings']['sender'] ) && is_array( $api_account['settings']['sender'] )
			? $api_account['settings']['sender']
			: array();
		$sender_config = isset( $api_account['sender_config'] ) && is_array( $api_account['sender_config'] )
			? $api_account['sender_config']
			: array();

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
								autocomplete="off"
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
								autocomplete="off"
								checked
							/>
							<span class="shipbg-toggle-slider"></span>
						</label>
					<?php } ?>
				</div>
			<?php } ?>

			<?php $this->render_credential_fields_section( $slug, $env_prefix, $fields, $api_account, $sender_config, $is_connected, $account_id, 'authentication' ); ?>
			<?php $this->render_sender_setup_section( $slug, $env_prefix, $fields, $api_account, $sender_config, $is_connected, $account_id ); ?>
			<?php $this->render_sender_fields( $slug, $env_prefix, $sender, $sender_config ); ?>
			<?php $this->render_shipment_defaults_section( $slug, $env_prefix, $api_account, $is_connected ); ?>
			<?php $this->render_checkout_exposure_section( $slug, $env_prefix, $fields, $api_account, $sender_config, $is_connected, $account_id ); ?>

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
	 * Render one credential section.
	 *
	 * @param string                    $slug          Carrier slug.
	 * @param string                    $env_prefix    Environment-prefixed ID namespace.
	 * @param array<string, array>      $fields        Credential field definitions.
	 * @param array<string, mixed>|null $api_account   API account data for pre-filling state.
	 * @param array<string, mixed>      $sender_config Public sender/account config.
	 * @param bool                      $is_connected  Whether the carrier account is connected.
	 * @param string                    $account_id    API account UUID.
	 * @param string                    $section       Section key.
	 */
	private function render_credential_fields_section( string $slug, string $env_prefix, array $fields, ?array $api_account, array $sender_config, bool $is_connected, string $account_id, string $section ): void {
		$section_fields = $this->get_credential_fields_for_section( $slug, $fields, $section );
		if ( empty( $section_fields ) ) {
			return;
		}

		$section_slug = str_replace( '_', '-', $section );
		$title        = CarrierSetupSections::section_title( CarrierSetupSections::AUTHENTICATION );
		$description  = CarrierSetupSections::section_description( CarrierSetupSections::AUTHENTICATION );

		if ( 'checkout' === $section ) {
			$title       = CarrierSetupSections::section_title( CarrierSetupSections::CHECKOUT );
			$description = CarrierSetupSections::section_description( CarrierSetupSections::CHECKOUT );
		}
		?>
		<div class="<?php echo esc_attr( 'shipbg-' . $section_slug . '-settings' ); ?>" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( $title ); ?></h4>
			<p class="description" style="margin: 0 0 12px;"><?php echo esc_html( $description ); ?></p>
			<table class="form-table" style="margin: 0;">
				<tbody>
				<?php foreach ( $section_fields as $field_key => $field ) { ?>
					<?php $this->render_credential_field_row( $slug, $env_prefix, (string) $field_key, $field, $api_account, $sender_config, $is_connected, $account_id, $section ); ?>
				<?php } ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Return credential fields assigned to one visual section.
	 *
	 * @param string               $slug    Carrier slug.
	 * @param array<string, array> $fields  Credential field definitions.
	 * @param string               $section Section key.
	 * @return array<string, array>
	 */
	private function get_credential_fields_for_section( string $slug, array $fields, string $section ): array {
		return CarrierSetupSections::credential_fields_for_section( $slug, $fields, $section );
	}

	/**
	 * Resolve the visual section for a credential-backed field.
	 *
	 * @param string $slug      Carrier slug.
	 * @param string $field_key Credential field key.
	 * @param array  $field     Field descriptor.
	 * @return string Section key.
	 */
	private function credential_field_section( string $slug, string $field_key, array $field ): string {
		return CarrierSetupSections::credential_field_section( $slug, $field_key, $field );
	}

	/**
	 * Whether a credential-backed field should be rendered despite ui_hidden.
	 *
	 * @param string $slug      Carrier slug.
	 * @param string $field_key Credential field key.
	 * @param string $section   Section key.
	 * @return bool
	 */
	private function force_credential_field_visible( string $slug, string $field_key, string $section ): bool {
		return CarrierSetupSections::force_credential_field_visible( $slug, $field_key, $section );
	}

	/**
	 * Whether a credential-backed field can render as a settings-page row.
	 *
	 * @param array $field         Field descriptor.
	 * @param bool  $force_visible Whether ui_hidden should be ignored.
	 * @return bool
	 */
	private function is_renderable_credential_field( array $field, bool $force_visible = false ): bool {
		return CarrierSetupSections::is_renderable_credential_field( $field, $force_visible );
	}

	/**
	 * Render a credential-backed field row.
	 *
	 * @param string                    $slug          Carrier slug.
	 * @param string                    $env_prefix    Environment-prefixed ID namespace.
	 * @param string                    $field_key     Credential field key.
	 * @param array<string, mixed>      $field         Field descriptor.
	 * @param array<string, mixed>|null $api_account   API account data for pre-filling state.
	 * @param array<string, mixed>      $sender_config Public sender/account config.
	 * @param bool                      $is_connected  Whether the carrier account is connected.
	 * @param string                    $account_id    API account UUID.
	 * @param string                    $section       Section key.
	 */
	private function render_credential_field_row( string $slug, string $env_prefix, string $field_key, array $field, ?array $api_account, array $sender_config, bool $is_connected, string $account_id, string $section ): void {
		$input_type             = $field['type'] ?? 'text';
		$placeholder            = '';
		$field_value            = '';
		$saved_value            = '';
		$is_sender_config_field = ! empty( $field['sender_config_field'] );
		$public_config          = isset( $api_account['sender_config'] ) && is_array( $api_account['sender_config'] )
			? $api_account['sender_config']
			: array();

		if ( $is_connected ) {
			$placeholder = 'password' === $input_type ? '••••••••' : __( '(already saved)', 'shipbg-for-woocommerce' );

			if ( array_key_exists( $field_key, $public_config ) ) {
				$saved_value = (string) $public_config[ $field_key ];
			}

			if ( '' !== $saved_value && ( ! empty( $field['preserve_saved_value'] ) || ( 'authentication' !== $section && 'password' !== $input_type ) ) ) {
				$field_value = $saved_value;
				$placeholder = '';
			}
		}

		$dynamic_source                 = isset( $field['dynamic_source'] ) ? (string) $field['dynamic_source'] : '';
		$dynamic_requires_saved_account = '' !== $dynamic_source && '' === $account_id;
		$field_id                       = 'shipbg-' . $env_prefix . $slug . '-' . $field_key;
		$required_identity_fields       = CarrierSetupRequirements::required_identity_fields( $slug, $sender_config, $sender_config );
		$is_required_identity           = in_array( $field_key, $required_identity_fields, true );
		$enhance_select                 = $dynamic_source || count( $field['options'] ?? array() ) > 5;
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $field_id ); ?>">
				<?php echo esc_html( $field['label'] ); ?>
				<?php if ( $is_required_identity ) { ?>
						<abbr class="required" title="required">*</abbr>
					<?php } ?>
				</label>
			</th>
			<td>
			<?php if ( 'select' === $input_type ) : ?>
						<select
							id="<?php echo esc_attr( $field_id ); ?>"
							class="regular-text <?php echo $is_sender_config_field ? 'shipbg-setting-field' : 'shipbg-credential-field'; ?><?php echo $enhance_select ? ' wc-enhanced-select shipbg-enhanced-select' : ''; ?><?php echo $dynamic_source ? ' shipbg-dynamic-select' : ''; ?>"
							<?php if ( $is_sender_config_field ) { ?>
								data-setting="<?php echo esc_attr( $field_key ); ?>"
							<?php } else { ?>
								data-field="<?php echo esc_attr( $field_key ); ?>"
							<?php } ?>
							data-shipbg-saved-value="<?php echo esc_attr( $saved_value ); ?>"
							autocomplete="off"
							<?php
							if ( $dynamic_source ) :
								?>
							data-shipbg-dynamic-source="<?php echo esc_attr( $dynamic_source ); ?>"<?php endif; ?>
						<?php echo $dynamic_requires_saved_account ? ' disabled' : ''; ?>
					>
						<?php
						$static_options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
						$default_value  = isset( $field['default'] ) ? (string) $field['default'] : '';
						$selected_value = '' !== $saved_value ? $saved_value : $default_value;
						?>
					<option value="">
						<?php
						echo esc_html(
							$dynamic_requires_saved_account
								? __( 'Save & Connect first to load options', 'shipbg-for-woocommerce' )
								: __( '— Select —', 'shipbg-for-woocommerce' )
						);
						?>
					</option>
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
							class="regular-text <?php echo $is_sender_config_field ? 'shipbg-setting-field' : 'shipbg-credential-field'; ?>"
							<?php if ( $is_sender_config_field ) { ?>
								data-setting="<?php echo esc_attr( $field_key ); ?>"
							<?php } else { ?>
								data-field="<?php echo esc_attr( $field_key ); ?>"
							<?php } ?>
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
						autocomplete="<?php echo esc_attr( 'password' === $input_type ? 'new-password' : 'off' ); ?>"
					/>
				<?php endif; ?>
				<?php
				if ( ! empty( $field['description'] ) ) {
					?>
					<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render sender identity and sender handoff controls.
	 *
	 * @param string                    $slug          Carrier slug.
	 * @param string                    $env_prefix    Environment-prefixed ID namespace.
	 * @param array<string, array>      $fields        Credential field definitions.
	 * @param array<string, mixed>|null $api_account   API account data for pre-filling state.
	 * @param array<string, mixed>      $sender_config Public sender/account config.
	 * @param bool                      $is_connected  Whether the carrier account is connected.
	 * @param string                    $account_id    API account UUID.
	 */
	private function render_sender_setup_section( string $slug, string $env_prefix, array $fields, ?array $api_account, array $sender_config, bool $is_connected, string $account_id ): void {
		$credential_fields = $this->get_credential_fields_for_section( $slug, $fields, 'sender_setup' );
		$defaults          = $this->get_carrier_defaults_from_account( $slug, $api_account );
		$setting_fields    = $this->get_sender_setup_setting_fields( $slug, $is_connected );
		$has_live_identity = $is_connected && in_array( $slug, array( 'speedy', 'sameday' ), true );

		if ( ! $has_live_identity && empty( $credential_fields ) && empty( $setting_fields ) ) {
			return;
		}
		?>
		<div class="shipbg-sender-setup-settings" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( CarrierSetupSections::section_title( CarrierSetupSections::SENDER_SETUP ) ); ?></h4>
			<p class="description" style="margin: 0 0 12px;">
				<?php echo esc_html( CarrierSetupSections::section_description( CarrierSetupSections::SENDER_SETUP ) ); ?>
			</p>
			<table class="form-table" style="margin: 0;">
				<tbody>
					<?php if ( 'speedy' === $slug && $is_connected ) { ?>
						<?php $this->render_speedy_sender_contract_row( $env_prefix, $sender_config ); ?>
					<?php } ?>
					<?php if ( 'sameday' === $slug && $is_connected ) { ?>
						<?php $this->render_sameday_pickup_point_row( $env_prefix, $sender_config ); ?>
					<?php } ?>
					<?php foreach ( $credential_fields as $field_key => $field ) { ?>
						<?php $this->render_credential_field_row( $slug, $env_prefix, (string) $field_key, $field, $api_account, $sender_config, $is_connected, $account_id, 'sender_setup' ); ?>
					<?php } ?>
					<?php foreach ( $setting_fields as $field ) { ?>
						<?php $this->render_field( $slug, $env_prefix, $defaults, $field ); ?>
					<?php } ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Get sender setup manifest fields for carriers that define them.
	 *
	 * @param string $slug         Carrier slug.
	 * @param bool   $is_connected Whether the carrier account is connected.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_sender_setup_setting_fields( string $slug, bool $is_connected ): array {
		$setting_keys = CarrierSetupSections::sender_setup_setting_keys( $slug );
		if ( ! $is_connected || empty( $setting_keys ) ) {
			return array();
		}

		return $this->get_manifest_settings_fields( $slug, $setting_keys );
	}

	/**
	 * Render the Speedy sender contract row.
	 *
	 * @param string               $env_prefix    Environment-prefixed ID namespace.
	 * @param array<string, mixed> $sender_config Public sender/account config.
	 */
	private function render_speedy_sender_contract_row( string $env_prefix, array $sender_config ): void {
		$speedy_sender_type    = (string) ( $sender_config['sender_type'] ?? '' );
		$stored_sender_account = '';
		if ( 'private_person' === $speedy_sender_type ) {
			$stored_sender_account = 'private_person';
		} elseif ( in_array( $speedy_sender_type, array( 'company', 'contract' ), true ) && ! empty( $sender_config['client_id'] ) ) {
			$stored_sender_account = (string) $sender_config['client_id'];
		}
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( 'shipbg-' . $env_prefix . 'speedy-sender-contract' ); ?>">
					<?php esc_html_e( 'Sender Contract', 'shipbg-for-woocommerce' ); ?>
					<abbr class="required" title="required">*</abbr>
				</label>
			</th>
			<td>
				<select
					id="shipbg-<?php echo esc_attr( $env_prefix ); ?>speedy-sender-contract"
					class="wc-enhanced-select shipbg-enhanced-select shipbg-setting-field shipbg-speedy-sender-contract"
					data-setting="sender_account"
					data-shipbg-saved-value="<?php echo esc_attr( $stored_sender_account ); ?>"
					autocomplete="off"
				>
					<option value=""><?php esc_html_e( '— Loading contracts… —', 'shipbg-for-woocommerce' ); ?></option>
				</select>
				<p class="shipbg-speedy-contracts-error description" style="color:#a00; display:none;"></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the Sameday sender warehouse row.
	 *
	 * @param string               $env_prefix    Environment-prefixed ID namespace.
	 * @param array<string, mixed> $sender_config Public sender/account config.
	 */
	private function render_sameday_pickup_point_row( string $env_prefix, array $sender_config ): void {
		$sameday_stored_pickup = isset( $sender_config['pickup_point_id'] ) ? (string) $sender_config['pickup_point_id'] : '';
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( 'shipbg-' . $env_prefix . 'sameday-pickup-point' ); ?>">
					<?php esc_html_e( 'Sender Warehouse', 'shipbg-for-woocommerce' ); ?>
					<abbr class="required" title="required">*</abbr>
				</label>
			</th>
			<td>
				<select
					id="shipbg-<?php echo esc_attr( $env_prefix ); ?>sameday-pickup-point"
					class="wc-enhanced-select shipbg-enhanced-select shipbg-setting-field shipbg-dynamic-select"
					data-setting="pickup_point_id"
					data-shipbg-dynamic-source="pickup_points"
					data-shipbg-saved-value="<?php echo esc_attr( $sameday_stored_pickup ); ?>"
					autocomplete="off"
				>
					<option value=""><?php esc_html_e( '— Loading sender warehouses… —', 'shipbg-for-woocommerce' ); ?></option>
				</select>
				<p class="shipbg-sameday-pickup-error description" style="color:#a00; display:none;"></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render defaults that affect shipment creation/labels.
	 *
	 * @param string                    $slug         Carrier slug.
	 * @param string                    $env_prefix   Environment-prefixed ID namespace.
	 * @param array<string, mixed>|null $api_account  API account data.
	 * @param bool                      $is_connected Whether the carrier account is connected.
	 */
	private function render_shipment_defaults_section( string $slug, string $env_prefix, ?array $api_account, bool $is_connected ): void {
		if ( ! $is_connected ) {
			return;
		}

		$defaults = $this->get_carrier_defaults_from_account( $slug, $api_account );
		$this->render_carrier_defaults(
			$slug,
			$env_prefix,
			$defaults,
			$is_connected,
			array(
				'exclude_fields' => CarrierSetupSections::sender_setup_setting_keys( $slug ),
			)
		);
	}

	/**
	 * Render checkout-facing visibility and price controls.
	 *
	 * @param string                    $slug          Carrier slug.
	 * @param string                    $env_prefix    Environment-prefixed ID namespace.
	 * @param array<string, array>      $fields        Credential field definitions.
	 * @param array<string, mixed>|null $api_account   API account data for pre-filling state.
	 * @param array<string, mixed>      $sender_config Public sender/account config.
	 * @param bool                      $is_connected  Whether the carrier account is connected.
	 * @param string                    $account_id    API account UUID.
	 */
	private function render_checkout_exposure_section( string $slug, string $env_prefix, array $fields, ?array $api_account, array $sender_config, bool $is_connected, string $account_id ): void {
		$checkout_fields  = $this->get_credential_fields_for_section( $slug, $fields, 'checkout' );
		$delivery_methods = CarrierService::get_carrier_delivery_methods( $slug );

		if ( empty( $checkout_fields ) && ! $is_connected ) {
			return;
		}
		?>
		<div class="shipbg-checkout-exposure-settings" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( CarrierSetupSections::section_title( CarrierSetupSections::CHECKOUT ) ); ?></h4>
			<p class="description" style="margin: 0 0 12px;">
				<?php echo esc_html( CarrierSetupSections::section_description( CarrierSetupSections::CHECKOUT ) ); ?>
			</p>
			<p class="description shipbg-checkout-exposure-actions" style="margin: -4px 0 12px; display: flex; flex-wrap: wrap; gap: 8px;">
				<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=pricing_rules' ) ); ?>">
					<?php esc_html_e( 'Open pricing rules', 'shipbg-for-woocommerce' ); ?>
				</a>
				<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=carrier_routing' ) ); ?>">
					<?php esc_html_e( 'Open carrier routing', 'shipbg-for-woocommerce' ); ?>
				</a>
			</p>

			<?php if ( ! empty( $checkout_fields ) ) { ?>
				<table class="form-table" style="margin: 0 0 12px;">
					<tbody>
					<?php foreach ( $checkout_fields as $field_key => $field ) { ?>
						<?php $this->render_credential_field_row( $slug, $env_prefix, (string) $field_key, $field, $api_account, $sender_config, $is_connected, $account_id, 'checkout' ); ?>
					<?php } ?>
					</tbody>
				</table>
			<?php } ?>

			<?php if ( 'postone' === $slug && $is_connected ) { ?>
				<?php $this->render_postone_product_selector( $env_prefix, $api_account ); ?>
			<?php } ?>

			<?php if ( 'direx' === $slug && $is_connected ) { ?>
				<?php $this->render_direx_product_selector( $env_prefix, $api_account ); ?>
			<?php } ?>

			<?php if ( 'speedy' === $slug && $is_connected ) { ?>
				<?php $this->render_speedy_service_selector( $env_prefix, $api_account ); ?>
			<?php } ?>

			<?php if ( ! empty( $delivery_methods ) && $is_connected ) { ?>
				<?php $this->render_delivery_methods_selector( $slug, $env_prefix, $api_account, $delivery_methods ); ?>
			<?php } ?>

			<?php if ( $is_connected ) { ?>
				<?php $this->render_excluded_countries_selector( $api_account ); ?>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Render PostOne checkout service toggles.
	 *
	 * @param string                    $env_prefix  Environment-prefixed ID namespace.
	 * @param array<string, mixed>|null $api_account API account data.
	 */
	private function render_postone_product_selector( string $env_prefix, ?array $api_account ): void {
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
		<div class="shipbg-postone-product-selector" style="margin: 12px 0;">
			<h5 style="margin: 0 0 8px;"><?php esc_html_e( 'PostOne services', 'shipbg-for-woocommerce' ); ?></h5>
			<p class="description" style="margin: 0 0 8px;">
				<?php esc_html_e( 'Select only the services included in your contract. Each selected service is quoted at checkout.', 'shipbg-for-woocommerce' ); ?>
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
					autocomplete="off"
				/>
		</div>
		<?php
	}

	/**
	 * Render Direx checkout service toggles.
	 *
	 * @param string                    $env_prefix  Environment-prefixed ID namespace.
	 * @param array<string, mixed>|null $api_account API account data.
	 */
	private function render_direx_product_selector( string $env_prefix, ?array $api_account ): void {
		$raw_enabled = $api_account['sender_config']['enabled_products'] ?? null;
		if ( is_array( $raw_enabled ) && ! empty( $raw_enabled ) ) {
			$enabled_products = array_map( 'strtoupper', $raw_enabled );
		} elseif ( is_string( $raw_enabled ) && '' !== $raw_enabled ) {
			$enabled_products = array_map( 'strtoupper', array_map( 'trim', explode( ',', $raw_enabled ) ) );
		} else {
			$enabled_products = array();
		}

		$stored_enabled_products = implode( ',', $enabled_products );
		$products_list_id        = 'shipbg-' . $env_prefix . 'direx-products-list';
		$products_hidden_id      = 'shipbg-' . $env_prefix . 'direx-enabled-products';
		?>
		<div class="shipbg-direx-product-selector" style="margin: 12px 0;">
			<h5 style="margin: 0 0 8px;"><?php esc_html_e( 'Direx services', 'shipbg-for-woocommerce' ); ?></h5>
			<p class="description" style="margin: 0 0 8px;">
				<?php esc_html_e( 'Select only the services included in your contract. Each selected service is quoted at checkout.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<div id="<?php echo esc_attr( $products_list_id ); ?>" class="shipbg-direx-products-list">
				<em><?php esc_html_e( 'Loading…', 'shipbg-for-woocommerce' ); ?></em>
			</div>
			<p class="shipbg-direx-products-error" style="display:none;color:#b32d2e;margin:6px 0 0;"></p>
			<input
					type="hidden"
					class="shipbg-credential-field"
					data-field="enabled_products"
					id="<?php echo esc_attr( $products_hidden_id ); ?>"
					value="<?php echo esc_attr( $stored_enabled_products ); ?>"
					autocomplete="off"
				/>
		</div>
		<?php
	}

	/**
	 * Render Speedy checkout service toggles.
	 *
	 * @param string                    $env_prefix  Environment-prefixed ID namespace.
	 * @param array<string, mixed>|null $api_account API account data.
	 */
	private function render_speedy_service_selector( string $env_prefix, ?array $api_account ): void {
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
		<div class="shipbg-speedy-service-selector" style="margin: 12px 0;">
			<h5 style="margin: 0 0 8px;"><?php esc_html_e( 'Speedy services', 'shipbg-for-woocommerce' ); ?></h5>
			<p class="description" style="margin: 0 0 8px;">
				<?php esc_html_e( 'Select which Speedy services are allowed for rate calculation. Only checked services will be used when calculating shipping cost; the cheapest applicable rate is shown at checkout.', 'shipbg-for-woocommerce' ); ?>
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
					autocomplete="off"
				/>
		</div>
		<?php
	}

	/**
	 * Render delivery-method checkout toggles.
	 *
	 * @param string                    $slug             Carrier slug.
	 * @param string                    $env_prefix       Environment-prefixed ID namespace.
	 * @param array<string, mixed>|null $api_account      API account data.
	 * @param array<string, string>     $delivery_methods Delivery methods.
	 */
	private function render_delivery_methods_selector( string $slug, string $env_prefix, ?array $api_account, array $delivery_methods ): void {
		$raw_allowed = $api_account['settings']['allowed_delivery_methods'] ?? null;
		// null means all enabled (backward compatible).
		$allowed_methods = is_array( $raw_allowed ) ? $raw_allowed : array_keys( $delivery_methods );
		$stored_allowed  = implode( ',', $allowed_methods );
		?>
		<div class="shipbg-delivery-methods-selector" style="margin: 12px 0;">
			<h5 style="margin: 0 0 8px;"><?php esc_html_e( 'Delivery methods', 'shipbg-for-woocommerce' ); ?></h5>
			<p class="description" style="margin: 0 0 8px;">
				<?php esc_html_e( 'Select which delivery options appear at checkout for this carrier. Unchecking all methods disables this carrier in rate calculations.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<?php foreach ( $delivery_methods as $method_key => $method_label ) { ?>
			<label style="display: block; margin: 0 0 4px;">
				<input
						type="checkbox"
						class="shipbg-delivery-method-checkbox"
						value="<?php echo esc_attr( $method_key ); ?>"
						autocomplete="off"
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
					autocomplete="off"
				/>
		</div>
		<?php
	}

	/**
	 * Render excluded-country checkout filter.
	 *
	 * @param array<string, mixed>|null $api_account API account data.
	 */
	private function render_excluded_countries_selector( ?array $api_account ): void {
		$raw_excluded       = $api_account['settings']['excluded_countries'] ?? null;
		$excluded_countries = self::normalise_country_code_list( $raw_excluded );
		$countries          = $this->get_country_options();
		?>
		<div class="shipbg-excluded-countries-selector" style="margin: 12px 0 0;">
			<h5 style="margin: 0 0 8px;"><?php esc_html_e( 'Excluded countries', 'shipbg-for-woocommerce' ); ?></h5>
			<p class="description" style="margin: 0 0 8px;">
				<?php esc_html_e( 'Select destination countries where this carrier must be excluded from rate calculations.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<select
				class="wc-enhanced-select shipbg-enhanced-select shipbg-setting-field"
				data-setting="excluded_countries"
				data-placeholder="<?php esc_attr_e( 'Select countries', 'shipbg-for-woocommerce' ); ?>"
				multiple="multiple"
				autocomplete="off"
				style="width: 100%;"
			>
				<?php foreach ( $countries as $country_code => $country_name ) { ?>
					<option value="<?php echo esc_attr( (string) $country_code ); ?>"<?php selected( in_array( strtoupper( (string) $country_code ), $excluded_countries, true ) ); ?>>
						<?php echo esc_html( (string) $country_name ); ?>
					</option>
				<?php } ?>
			</select>
		</div>
		<?php
	}

	/**
	 * Get the saved defaults bag for one carrier account.
	 *
	 * @param string                    $slug        Carrier slug.
	 * @param array<string, mixed>|null $api_account API account data.
	 * @return array<string, mixed>
	 */
	private function get_carrier_defaults_from_account( string $slug, ?array $api_account ): array {
		$settings_key = $slug . '_defaults';

		return isset( $api_account['settings'][ $settings_key ] ) && is_array( $api_account['settings'][ $settings_key ] )
			? $api_account['settings'][ $settings_key ]
			: array();
	}

	/**
	 * Get carrier manifest settings fields filtered by storage/wire key.
	 *
	 * @param string        $slug         Carrier slug.
	 * @param array<string> $only_fields  Storage keys to include; empty means all.
	 * @param array<string> $exclude_keys Storage keys to exclude.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_manifest_settings_fields( string $slug, array $only_fields = array(), array $exclude_keys = array() ): array {
		$manifest = $this->carrier_service->get_carrier_manifest();
		$entry    = isset( $manifest[ $slug ] ) && is_array( $manifest[ $slug ] ) ? $manifest[ $slug ] : null;

		if ( null === $entry ) {
			return array();
		}

		$fields = array();
		foreach ( CarrierFieldRegistry::for_surface( $entry, 'settings' ) as $field ) {
			// Custom-rendered widgets (non-empty 'render', e.g. speedy parcels,
			// pigeon service_codes) are metabox-only by design; guard anyway.
			if ( ! empty( $field['render'] ) ) {
				continue;
			}

			$storage_key = $this->field_storage_key( $field );
			if ( ! empty( $only_fields ) && ! in_array( $storage_key, $only_fields, true ) ) {
				continue;
			}

			if ( in_array( $storage_key, $exclude_keys, true ) ) {
				continue;
			}

			$fields[] = $field;
		}

		return $fields;
	}

	/**
	 * Get the storage key for a manifest settings field.
	 *
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @return string
	 */
	private function field_storage_key( array $field ): string {
		return (string) ( $field['wire_key'] ?? $field['key'] );
	}

	/**
	 * Render carrier-specific default settings from the backend /carriers manifest.
	 *
	 * The field list is the carrier's manifest entry filtered to the
	 * 'settings' surface via CarrierFieldRegistry::for_surface(). Every input
	 * carries data-setting = the field's wire key, so the save JS posts wire
	 * keys and merchant defaults in courier_account.settings.{carrier}_defaults
	 * are stored under the same keys the shipment wire body uses.
	 *
	 * Zero-fallback: when the manifest is unavailable no hand-written field
	 * list is substituted — an inline notice is rendered instead so the
	 * merchant sees the API failure.
	 *
	 * @param string $slug         Carrier slug.
	 * @param string $env_prefix   Environment prefix (e.g. "sandbox-").
	 * @param array  $defaults     Saved default values (storage-keyed).
	 * @param bool   $is_connected Whether the carrier account is connected.
	 * @param array  $options      Optional field filters.
	 * @return void
	 */
	private function render_carrier_defaults( string $slug, string $env_prefix, array $defaults, bool $is_connected, array $options = array() ): void {
		if ( ! $is_connected ) {
			return;
		}

		$meta = $this->get_carrier_defaults_meta( $slug );
		if ( empty( $meta ) ) {
			return;
		}

		$only_fields        = isset( $options['only_fields'] ) && is_array( $options['only_fields'] ) ? array_values( $options['only_fields'] ) : array();
		$exclude_fields     = isset( $options['exclude_fields'] ) && is_array( $options['exclude_fields'] ) ? array_values( $options['exclude_fields'] ) : array();
		$include_local_rows = ! array_key_exists( 'include_local_rows', $options ) || (bool) $options['include_local_rows'];
		$manifest           = $this->carrier_service->get_carrier_manifest();
		$entry              = isset( $manifest[ $slug ] ) && is_array( $manifest[ $slug ] ) ? $manifest[ $slug ] : null;

		if ( null === $entry ) {
			?>
			<div class="notice notice-warning inline shipbg-carrier-fields-unavailable">
				<p><?php esc_html_e( 'ShipBG: carrier fields unavailable — check the API connection.', 'shipbg-for-woocommerce' ); ?></p>
			</div>
			<?php
			return;
		}

		$fields = $this->get_manifest_settings_fields( $slug, $only_fields, $exclude_fields );

		// The BoxNow COD gate is plugin-local (not on the manifest) — see
		// render_boxnow_cod_gate_row(). It must render even though it is not
		// a manifest field.
		$has_local_rows = $include_local_rows && ( 'boxnow' === $slug );

		if ( empty( $fields ) && ! $has_local_rows ) {
			return;
		}

		$table_fields   = array();
		$outside_fields = array();

		foreach ( $fields as $field ) {
			// async_select fields (e.g. the Econt COD agreement) render as a
			// standalone panel after the table; everything else is a table row.
			if ( 'async_select' === ( $field['type'] ?? '' ) ) {
				$outside_fields[] = $field;
			} else {
				$table_fields[] = $field;
			}
		}

		?>
		<div class="<?php echo esc_attr( $meta['wrapper_class'] ); ?>" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( $meta['title'] ); ?></h4>
			<p class="description" style="margin: 0 0 12px;"><?php echo esc_html( $meta['description'] ); ?></p>

			<?php if ( ! empty( $table_fields ) || $has_local_rows ) { ?>
				<table class="form-table"<?php echo '' !== $meta['table_style'] ? ' style="' . esc_attr( $meta['table_style'] ) . '"' : ''; ?>>
					<tbody>
						<?php if ( 'boxnow' === $slug ) { ?>
							<?php $this->render_boxnow_cod_gate_row( $env_prefix, $defaults ); ?>
						<?php } ?>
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
	 * Render sender fields stored on this carrier account.
	 *
	 * @param string               $slug          Carrier slug.
	 * @param string               $env_prefix    Environment prefix.
	 * @param array<string, mixed> $sender        Saved sender details.
	 * @param array<string, mixed> $sender_config Saved sender/account config.
	 * @return void
	 */
	private function render_sender_fields( string $slug, string $env_prefix, array $sender, array $sender_config ): void {
		$fields    = array(
			'name'          => __( 'Name', 'shipbg-for-woocommerce' ),
			'company'       => __( 'Company', 'shipbg-for-woocommerce' ),
			'phone'         => __( 'Phone', 'shipbg-for-woocommerce' ),
			'email'         => __( 'Email', 'shipbg-for-woocommerce' ),
			'country_code'  => __( 'Country', 'shipbg-for-woocommerce' ),
			'city'          => __( 'City', 'shipbg-for-woocommerce' ),
			'postal_code'   => __( 'Postal Code', 'shipbg-for-woocommerce' ),
			'street'        => __( 'Street', 'shipbg-for-woocommerce' ),
			'street_number' => __( 'Street Number', 'shipbg-for-woocommerce' ),
		);
		$required  = CarrierSetupRequirements::required_sender_fields( $slug, $sender_config, $sender_config );
		$countries = function_exists( 'WC' ) && WC() && WC()->countries
			? WC()->countries->get_countries()
			: array( 'BG' => __( 'Bulgaria', 'shipbg-for-woocommerce' ) );
		?>
		<div class="shipbg-sender-settings" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
			<h4 style="margin: 0 0 8px;"><?php echo esc_html( CarrierSetupSections::section_title( CarrierSetupSections::SENDER_INFORMATION ) ); ?></h4>
			<p class="description" style="margin: 0 0 12px;"><?php echo esc_html( CarrierSetupSections::section_description( CarrierSetupSections::SENDER_INFORMATION ) ); ?></p>
			<table class="form-table" style="margin: 0;">
				<tbody>
				<?php foreach ( $fields as $key => $label ) { ?>
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( 'shipbg-' . $env_prefix . 'sender-' . str_replace( '_', '-', $key ) ); ?>">
								<?php echo esc_html( $label ); ?>
								<?php if ( in_array( $key, $required, true ) ) { ?>
									<abbr class="required" title="required">*</abbr>
								<?php } ?>
							</label>
						</th>
						<td>
							<?php if ( 'country_code' === $key ) { ?>
									<select
										id="<?php echo esc_attr( 'shipbg-' . $env_prefix . 'sender-' . str_replace( '_', '-', $key ) ); ?>"
										name="<?php echo esc_attr( 'sbg_na_' . wp_rand( 100000, 999999 ) ); ?>"
										class="wc-enhanced-select shipbg-enhanced-select shipbg-setting-field"
										data-setting="<?php echo esc_attr( 'sender.' . $key ); ?>"
										autocomplete="off"
									>
									<option value=""><?php esc_html_e( 'Select country', 'shipbg-for-woocommerce' ); ?></option>
									<?php foreach ( $countries as $country_code => $country_name ) { ?>
										<option value="<?php echo esc_attr( (string) $country_code ); ?>"<?php selected( (string) ( $sender[ $key ] ?? '' ), (string) $country_code ); ?>>
											<?php echo esc_html( (string) $country_name ); ?>
										</option>
									<?php } ?>
								</select>
							<?php } else { ?>
								<input
									type="text"
									id="<?php echo esc_attr( 'shipbg-' . $env_prefix . 'sender-' . str_replace( '_', '-', $key ) ); ?>"
									name="<?php echo esc_attr( 'sbg_na_' . wp_rand( 100000, 999999 ) ); ?>"
									class="regular-text shipbg-setting-field"
									data-setting="<?php echo esc_attr( 'sender.' . $key ); ?>"
									value="<?php echo esc_attr( (string) ( $sender[ $key ] ?? '' ) ); ?>"
									autocomplete="off"
									autocorrect="off"
									autocapitalize="off"
									spellcheck="false"
								/>
							<?php } ?>
						</td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Presentation metadata for fields whose settings-page markup the admin JS
	 * targets by exact id/class (select2 office search, agreement lookup,
	 * HS-code search, insurance discovery, send-from toggles).
	 *
	 * The manifest is the source of truth for WHICH fields exist; this map
	 * only pins the legacy DOM hooks (ids/classes/panel chrome) that
	 * assets/js/admin/carrier-settings.js binds to, so the search widgets and
	 * conditional toggles keep functioning.
	 *
	 * @param string $slug     Carrier slug.
	 * @param string $wire_key Manifest wire key of the field.
	 * @return array<string, mixed> Widget configuration (empty for plain fields).
	 */
	private function get_field_widget_config( string $slug, string $wire_key ): array {
		$map = array(
			// JS: initSpeedyDefaults() derives the row id from the select id
			// ('speedy-default-office' → 'speedy-office-row') and toggles the
			// row from the .shipbg-speedy-send-from select.
			'speedy.sender_office_id'  => array(
				'style'        => 'office_row_inline',
				'select_id'    => 'default-office',
				'row_id'       => 'office-row',
				'search_class' => 'shipbg-speedy-default-office shipbg-speedy-sender-office',
				'search_style' => 'min-width: 300px;',
				'error_class'  => 'shipbg-speedy-default-office-error',
				// The manifest carries no applies_when for this field; the JS
				// class toggle owns visibility. Mirrored server-side so the row
				// does not flash before JS runs (same as the legacy markup).
				'depends'      => array( 'send_from' => 'office' ),
			),
			// JS: initEcontOffices() — select id → row id replace
			// ('econt-sender-office' → 'econt-office-row'), hidden
			// input[id$="econt-sender-office-code"], .shipbg-econt-send-from.
			'econt.sender_office_code' => array(
				'style'             => 'office_row_panel',
				'select_id'         => 'sender-office',
				'row_id'            => 'office-row',
				'hidden_id'         => 'sender-office-code',
				'panel_class'       => 'shipbg-econt-office-selector',
				'search_class'      => 'shipbg-econt-sender-office',
				'search_style'      => 'width: 100%;',
				'error_class'       => 'shipbg-econt-offices-error',
				'panel_description' => __( 'Search for Econt office by name or city.', 'shipbg-for-woocommerce' ),
			),
			// JS: initEcontAgreements() — .shipbg-econt-cod-agreement select +
			// hidden input[id$="econt-cod-agreement-num"].
			'econt.cod_agreement_num'  => array(
				'style'             => 'agreement_panel',
				'select_id'         => 'cod-agreement',
				'hidden_id'         => 'cod-agreement-num',
				'panel_class'       => 'shipbg-econt-agreement-selector',
				'search_class'      => 'shipbg-econt-cod-agreement',
				'search_style'      => 'min-width: 300px;',
				'error_class'       => 'shipbg-econt-agreements-error',
				'panel_title'       => __( 'COD Agreement', 'shipbg-for-woocommerce' ),
				'panel_description' => __( 'Select COD collection agreement from your Econt profile.', 'shipbg-for-woocommerce' ),
			),
			// JS: initPostOneHsSelect() enhances this class with the HS-code
			// select2 lookup. The manifest declares the field as 'text', but the
			// settings page has always offered the search select, so render a
			// value-seeded <select> instead of a plain input.
			'postone.hs_code'          => array(
				'style'       => 'search_select',
				'input_class' => 'shipbg-setting-field shipbg-postone-hs-tariff-code',
				'input_style' => 'min-width:300px;',
			),
			// JS: initDirexHsSelect() owns Direx's HS-code lookup separately.
			'direx.hs_code'            => array(
				'style'       => 'search_select',
				'input_class' => 'shipbg-setting-field shipbg-direx-hs-tariff-code',
				'input_style' => 'min-width:300px;',
			),
			'postone.country_origin'   => array(
				'style' => 'country_select',
			),
			'direx.country_origin'     => array(
				'style' => 'country_select',
			),
			// JS: initPostOneInsurance() → loadDynamicSelect() rebuilds the
			// options from carrier discovery and re-selects the seeded value.
			'postone.insurance'        => array(
				'style'       => 'search_select',
				'input_class' => 'shipbg-setting-field shipbg-postone-insurance',
				'empty_label' => __( '— No insurance —', 'shipbg-for-woocommerce' ),
			),
			// JS: initDirexInsurance() owns Direx discovery separately.
			'direx.insurance'          => array(
				'style'       => 'search_select',
				'input_class' => 'shipbg-setting-field shipbg-direx-insurance',
				'empty_label' => __( '— No insurance —', 'shipbg-for-woocommerce' ),
			),
			// JS: initDirexCodMethods() owns Direx COD-method discovery separately.
			'direx.cod_method'         => array(
				'style'       => 'search_select',
				'input_class' => 'shipbg-setting-field shipbg-direx-cod-method',
				'empty_label' => __( '— No COD method —', 'shipbg-for-woocommerce' ),
			),
			// JS: the send-from selects drive the sender-office row toggles.
			'speedy.send_from'         => array(
				'input_class' => 'shipbg-setting-field shipbg-speedy-send-from',
			),
			'econt.send_from'          => array(
				'input_class' => 'shipbg-setting-field shipbg-econt-send-from',
			),
		);

		return $map[ $slug . '.' . $wire_key ] ?? array();
	}

	/**
	 * Resolve the current value for a manifest field on the settings surface.
	 *
	 * Precedence: saved value under the legacy storage key, then the manifest
	 * schema default, then empty string. Booleans normalise to '1'/'0'.
	 *
	 * @param string $slug     Carrier slug.
	 * @param array  $defaults Saved default values (storage-keyed).
	 * @param array  $field    Manifest field descriptor.
	 * @return string Current value.
	 */
	private function resolve_field_value( string $slug, array $defaults, array $field ): string {
		$storage_key = (string) ( $field['wire_key'] ?? $field['key'] );

		if ( array_key_exists( $storage_key, $defaults ) ) {
			$saved = $defaults[ $storage_key ];

			return is_bool( $saved ) ? ( $saved ? '1' : '0' ) : (string) $saved;
		}

		$default = $field['default'] ?? null;
		if ( null === $default ) {
			return '';
		}

		return is_bool( $default ) ? ( $default ? '1' : '0' ) : (string) $default;
	}

	/**
	 * Build the element id for a manifest field input.
	 *
	 * @param string $slug       Carrier slug.
	 * @param string $env_prefix Environment prefix.
	 * @param string $suffix     Id suffix (storage key or widget id suffix).
	 * @return string Element id.
	 */
	private function field_input_id( string $slug, string $env_prefix, string $suffix ): string {
		return 'shipbg-' . $env_prefix . $slug . '-' . str_replace( '_', '-', $suffix );
	}

	/**
	 * Whether a field's applies_when conditions are currently met.
	 *
	 * Dependency keys are wire keys; values are read from the storage-keyed
	 * defaults bag. A missing dependency value counts as not met — the
	 * settings JS re-evaluates visibility on load and on change, so this only
	 * controls the initial server-rendered state.
	 *
	 * @param string $slug       Carrier slug.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @param array  $conditions Map of dependency wire key to expected value.
	 * @return bool True when every condition matches.
	 */
	private function applies_when_met( string $slug, array $defaults, array $conditions ): bool {
		foreach ( $conditions as $dep_wire => $expected ) {
			$dep_storage = (string) $dep_wire;
			$current     = isset( $defaults[ $dep_storage ] ) ? (string) $defaults[ $dep_storage ] : '';

			if ( $current !== (string) $expected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Dispatch a manifest field to the correct settings-surface renderer.
	 *
	 * @param string $slug       Carrier slug.
	 * @param string $env_prefix Environment prefix.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @param array  $field      Manifest field descriptor.
	 * @return void
	 */
	private function render_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$type     = (string) ( $field['type'] ?? 'text' );
		$wire_key = (string) ( $field['wire_key'] ?? $field['key'] );
		$widget   = $this->get_field_widget_config( $slug, $wire_key );

		// Carrier-specific search widgets (office/agreement panels, HS-code
		// select2) are JS-coupled settings-page chrome the manifest schema
		// cannot express; they stay here. Everything else — the plain
		// data-driven text/select/checkbox rows — is rendered by the shared
		// CarrierFieldRenderer (SSOT) so the settings and metabox surfaces can
		// never drift.
		if ( 'office_search' === $type ) {
			$this->render_office_search_field( $slug, $env_prefix, $defaults, $field, $widget );
			return;
		}

		if ( 'async_select' === $type ) {
			$this->render_async_select_field( $slug, $env_prefix, $defaults, $field, $widget );
			return;
		}

		if ( isset( $widget['style'] ) && 'search_select' === $widget['style'] ) {
			$this->render_search_select_field( $slug, $env_prefix, $defaults, $field, $widget );
			return;
		}

		if ( isset( $widget['style'] ) && 'country_select' === $widget['style'] ) {
			$this->render_country_select_field( $slug, $env_prefix, $defaults, $field );
			return;
		}

		// Plain manifest fields → shared renderer. The renderer resolves the
		// storage key, element id and label itself; the caller resolves the
		// current value (legacy storage-key precedence) and passes it in.
		$value = $this->resolve_field_value( $slug, $defaults, $field );
		if ( isset( $widget['input_class'] ) ) {
			$field['settings_input_class'] = (string) $widget['input_class'];
		}

		echo wp_kses(
			( new CarrierFieldRenderer( $slug ) )
				->for_settings( $env_prefix )
				->render( $field, 'settings', $value, true ),
			$this->settings_field_kses()
		);
	}

	/**
	 * Allowed-HTML map for settings-surface field rows emitted by
	 * CarrierFieldRenderer, so the delegated markup passes through wp_kses
	 * unchanged while satisfying the output-escaping standard.
	 *
	 * @return array<string, array<string, bool>> wp_kses allowed-tags map.
	 */
	private function settings_field_kses(): array {
		return array(
			'tr'     => array(),
			'th'     => array( 'scope' => true ),
			'td'     => array(),
			'label'  => array( 'for' => true ),
			'input'  => array(
				'type'         => true,
				'id'           => true,
				'class'        => true,
				'data-setting' => true,
				'value'        => true,
				'checked'      => true,
				'autocomplete' => true,
			),
			'select' => array(
				'id'           => true,
				'class'        => true,
				'data-setting' => true,
				'autocomplete' => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
			'p'      => array( 'class' => true ),
		);
	}

	/**
	 * Render a value-seeded search select (options load via JS at runtime).
	 *
	 * Used for carrier HS-code lookup and insurance discovery: the <select>
	 * starts with only the saved value (plus an optional placeholder option)
	 * and the admin JS (select2 ajax / loadDynamicSelect) populates it.
	 *
	 * @param string $slug       Carrier slug.
	 * @param string $env_prefix Environment prefix.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @param array  $field      Manifest field descriptor.
	 * @param array  $widget     Widget configuration (input_class/input_style/empty_label).
	 * @return void
	 */
	private function render_search_select_field( string $slug, string $env_prefix, array $defaults, array $field, array $widget ): void {
		$key         = (string) $field['key'];
		$wire_key    = (string) ( $field['wire_key'] ?? $key );
		$storage_key = $wire_key;
		$value       = $this->resolve_field_value( $slug, $defaults, $field );
		$input_id    = $this->field_input_id( $slug, $env_prefix, $storage_key );
		$input_class = isset( $widget['input_class'] ) ? (string) $widget['input_class'] : 'shipbg-setting-field';
		$input_style = isset( $widget['input_style'] ) ? (string) $widget['input_style'] : '';
		$label       = CarrierFieldLabels::get( $slug . '.' . $key );
		$description = $this->resolve_field_description( $field );
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			</th>
			<td>
				<select id="<?php echo esc_attr( $input_id ); ?>" class="<?php echo esc_attr( $input_class ); ?>" data-setting="<?php echo esc_attr( $storage_key ); ?>" autocomplete="off"<?php echo '' !== $input_style ? ' style="' . esc_attr( $input_style ) . '"' : ''; ?>>
					<?php if ( isset( $widget['empty_label'] ) ) { ?>
						<option value=""><?php echo esc_html( (string) $widget['empty_label'] ); ?></option>
					<?php } ?>
					<?php if ( '' !== $value ) { ?>
						<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value ); ?></option>
					<?php } ?>
				</select>
				<?php if ( '' !== $description ) { ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render an ISO country selector for a carrier setting.
	 *
	 * @param string               $slug       Carrier slug.
	 * @param string               $env_prefix Environment prefix.
	 * @param array<string, mixed> $defaults   Saved carrier defaults.
	 * @param array<string, mixed> $field      Manifest field descriptor.
	 */
	private function render_country_select_field( string $slug, string $env_prefix, array $defaults, array $field ): void {
		$key          = (string) $field['key'];
		$storage_key  = (string) ( $field['wire_key'] ?? $key );
		$value        = $this->resolve_field_value( $slug, $defaults, $field );
		$input_id     = $this->field_input_id( $slug, $env_prefix, $storage_key );
		$label        = CarrierFieldLabels::get( $slug . '.' . $key );
		$description  = $this->resolve_field_description( $field );
		$countries    = CountryOptions::all();
		$country_code = strtoupper( trim( $value ) );
		$is_available = ! empty( $countries )
			&& ( ! array_key_exists( $storage_key, $defaults ) || is_string( $defaults[ $storage_key ] ) )
			&& ( '' === $country_code || array_key_exists( $country_code, $countries ) );
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			</th>
			<td>
				<select
					id="<?php echo esc_attr( $input_id ); ?>"
					class="wc-enhanced-select shipbg-enhanced-select<?php echo $is_available ? ' shipbg-setting-field' : ''; ?>"
					<?php echo $is_available ? 'data-setting="' . esc_attr( $storage_key ) . '"' : 'disabled'; ?>
					data-placeholder="<?php echo esc_attr( __( 'Select country', 'shipbg-for-woocommerce' ) ); ?>"
					autocomplete="off"
				>
					<option value=""><?php echo esc_html( $is_available ? __( 'Select country', 'shipbg-for-woocommerce' ) : __( 'Country list unavailable', 'shipbg-for-woocommerce' ) ); ?></option>
					<?php foreach ( $countries as $country_code => $country_name ) { ?>
						<option value="<?php echo esc_attr( $country_code ); ?>"<?php selected( strtoupper( trim( $value ) ), $country_code ); ?>>
							<?php echo esc_html( $country_name ); ?>
						</option>
					<?php } ?>
				</select>
				<?php if ( ! $is_available ) { ?>
					<p class="description"><?php echo esc_html( __( 'Reload the page and try again.', 'shipbg-for-woocommerce' ) ); ?></p>
				<?php } ?>
				<?php if ( '' !== $description ) { ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render an office/pickup-point search field from a manifest descriptor.
	 *
	 * Two widget styles exist, matching the legacy hand-rendered markup the
	 * admin JS targets:
	 *
	 * - 'office_row_inline' (Speedy): a <tr> with th/td and a bare search
	 *   select that carries data-setting + data-selected-office itself.
	 * - 'office_row_panel' (Econt): a <tr> wrapping a panel with title, a
	 *   search select, and a hidden input that carries data-setting.
	 *
	 * Unmapped office_search fields render a minimal value-seeded select so
	 * the saved value still round-trips visibly.
	 *
	 * @param string $slug       Carrier slug.
	 * @param string $env_prefix Environment prefix.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @param array  $field      Manifest field descriptor.
	 * @param array  $widget     Widget configuration.
	 * @return void
	 */
	private function render_office_search_field( string $slug, string $env_prefix, array $defaults, array $field, array $widget ): void {
		$key          = (string) $field['key'];
		$wire_key     = (string) ( $field['wire_key'] ?? $key );
		$storage_key  = $wire_key;
		$value        = $this->resolve_field_value( $slug, $defaults, $field );
		$label        = CarrierFieldLabels::get( $slug . '.' . $key );
		$style        = isset( $widget['style'] ) ? (string) $widget['style'] : '';
		$applies_when = isset( $field['applies_when'] ) && is_array( $field['applies_when'] ) ? $field['applies_when'] : array();
		$depends      = ! empty( $applies_when ) ? $applies_when : ( isset( $widget['depends'] ) && is_array( $widget['depends'] ) ? $widget['depends'] : array() );
		$row_hidden   = ! empty( $depends ) && ! $this->applies_when_met( $slug, $defaults, $depends );
		$aw_json      = ! empty( $depends ) ? (string) wp_json_encode( $depends ) : '';

		if ( 'office_row_inline' === $style ) {
			$row_id       = $this->field_input_id( $slug, $env_prefix, (string) $widget['row_id'] );
			$select_id    = $this->field_input_id( $slug, $env_prefix, (string) $widget['select_id'] );
			$search_style = isset( $widget['search_style'] ) ? (string) $widget['search_style'] : '';
			$error_class  = isset( $widget['error_class'] ) ? (string) $widget['error_class'] : '';
			?>
			<tr id="<?php echo esc_attr( $row_id ); ?>"<?php echo '' !== $aw_json ? ' data-shipbg-applies-when="' . esc_attr( $aw_json ) . '"' : ''; ?><?php echo $row_hidden ? ' style="display:none;"' : ''; ?>>
				<th scope="row">
					<label for="<?php echo esc_attr( $select_id ); ?>"><?php echo esc_html( $label ); ?></label>
				</th>
				<td>
					<select
						id="<?php echo esc_attr( $select_id ); ?>"
						class="shipbg-setting-field <?php echo esc_attr( (string) $widget['search_class'] ); ?>"
							data-setting="<?php echo esc_attr( $storage_key ); ?>"
							data-selected-office="<?php echo esc_attr( $value ); ?>"
							autocomplete="off"
							<?php echo '' !== $search_style ? 'style="' . esc_attr( $search_style ) . '"' : ''; ?>
						></select>
					<?php if ( '' !== $error_class ) { ?>
						<p class="<?php echo esc_attr( $error_class ); ?> description" style="color:#a00; display:none;"></p>
					<?php } ?>
				</td>
			</tr>
			<?php
			return;
		}

		if ( 'office_row_panel' === $style ) {
			$row_id       = $this->field_input_id( $slug, $env_prefix, (string) $widget['row_id'] );
			$select_id    = $this->field_input_id( $slug, $env_prefix, (string) $widget['select_id'] );
			$hidden_id    = $this->field_input_id( $slug, $env_prefix, (string) $widget['hidden_id'] );
			$search_style = isset( $widget['search_style'] ) ? (string) $widget['search_style'] : '';
			$error_class  = isset( $widget['error_class'] ) ? (string) $widget['error_class'] : '';
			?>
			<tr id="<?php echo esc_attr( $row_id ); ?>"<?php echo '' !== $aw_json ? ' data-shipbg-applies-when="' . esc_attr( $aw_json ) . '"' : ''; ?><?php echo $row_hidden ? ' style="display:none;"' : ''; ?>>
				<td colspan="2" style="padding: 0;">
					<div class="<?php echo esc_attr( (string) $widget['panel_class'] ); ?>" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
						<h4 style="margin: 0 0 8px;"><?php echo esc_html( $label ); ?></h4>
						<p class="description" style="margin: 0 0 8px;"><?php echo esc_html( (string) ( $widget['panel_description'] ?? '' ) ); ?></p>
						<select id="<?php echo esc_attr( $select_id ); ?>" class="<?php echo esc_attr( (string) $widget['search_class'] ); ?>" autocomplete="off"<?php echo '' !== $search_style ? ' style="' . esc_attr( $search_style ) . '"' : ''; ?>></select>
						<input
							type="hidden"
							id="<?php echo esc_attr( $hidden_id ); ?>"
							class="shipbg-setting-field"
							data-setting="<?php echo esc_attr( $storage_key ); ?>"
							value="<?php echo esc_attr( $value ); ?>"
							autocomplete="off"
						/>
						<?php if ( '' !== $error_class ) { ?>
							<p class="<?php echo esc_attr( $error_class ); ?> description" style="color:#a00; display:none;"></p>
						<?php } ?>
					</div>
				</td>
			</tr>
			<?php
			return;
		}

		// Unmapped office_search: no JS hooks exist for it, so render a plain
		// value-seeded select — the saved value round-trips and the missing
		// search wiring is visible rather than silently dropped.
		$input_id = $this->field_input_id( $slug, $env_prefix, $storage_key );
		?>
		<tr<?php echo '' !== $aw_json ? ' data-shipbg-applies-when="' . esc_attr( $aw_json ) . '"' : ''; ?><?php echo $row_hidden ? ' style="display:none;"' : ''; ?>>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			</th>
			<td>
				<select id="<?php echo esc_attr( $input_id ); ?>" class="shipbg-setting-field" data-setting="<?php echo esc_attr( $storage_key ); ?>" autocomplete="off">
					<?php if ( '' !== $value ) { ?>
						<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value ); ?></option>
					<?php } ?>
				</select>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render an async_select field from a manifest descriptor.
	 *
	 * With an 'agreement_panel' widget config (Econt COD agreement) this
	 * reproduces the legacy standalone panel: a lookup select the admin JS
	 * populates, plus a hidden input that carries data-setting. Unmapped
	 * async_select fields render a minimal value-seeded select.
	 *
	 * @param string $slug       Carrier slug.
	 * @param string $env_prefix Environment prefix.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @param array  $field      Manifest field descriptor.
	 * @param array  $widget     Widget configuration.
	 * @return void
	 */
	private function render_async_select_field( string $slug, string $env_prefix, array $defaults, array $field, array $widget ): void {
		$key         = (string) $field['key'];
		$wire_key    = (string) ( $field['wire_key'] ?? $key );
		$storage_key = $wire_key;
		$value       = $this->resolve_field_value( $slug, $defaults, $field );
		$style       = isset( $widget['style'] ) ? (string) $widget['style'] : '';

		if ( 'agreement_panel' === $style ) {
			$select_id    = $this->field_input_id( $slug, $env_prefix, (string) $widget['select_id'] );
			$hidden_id    = $this->field_input_id( $slug, $env_prefix, (string) $widget['hidden_id'] );
			$search_style = isset( $widget['search_style'] ) ? (string) $widget['search_style'] : '';
			?>
			<div class="<?php echo esc_attr( (string) $widget['panel_class'] ); ?>" style="margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
				<h4 style="margin: 0 0 8px;"><?php echo esc_html( (string) ( $widget['panel_title'] ?? '' ) ); ?></h4>
				<p class="description" style="margin: 0 0 8px;"><?php echo esc_html( (string) ( $widget['panel_description'] ?? '' ) ); ?></p>
				<select id="<?php echo esc_attr( $select_id ); ?>" class="<?php echo esc_attr( (string) $widget['search_class'] ); ?>" autocomplete="off"<?php echo '' !== $search_style ? ' style="' . esc_attr( $search_style ) . '"' : ''; ?>>
					<option value=""><?php esc_html_e( '— Loading agreements… —', 'shipbg-for-woocommerce' ); ?></option>
				</select>
				<input
					type="hidden"
					id="<?php echo esc_attr( $hidden_id ); ?>"
					class="shipbg-setting-field"
					data-setting="<?php echo esc_attr( $storage_key ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					autocomplete="off"
				/>
				<p class="<?php echo esc_attr( (string) $widget['error_class'] ); ?> description" style="color:#a00; display:none;"></p>
			</div>
			<?php
			return;
		}

		// Unmapped async_select: no JS hooks exist for it — render a plain
		// value-seeded select so the saved value still round-trips visibly.
		$label    = CarrierFieldLabels::get( $slug . '.' . $key );
		$input_id = $this->field_input_id( $slug, $env_prefix, $storage_key );
		?>
		<div style="margin: 8px 0;">
			<label for="<?php echo esc_attr( $input_id ); ?>" style="display: block; margin-bottom: 4px; font-weight: 600;"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $input_id ); ?>" class="shipbg-setting-field" data-setting="<?php echo esc_attr( $storage_key ); ?>" autocomplete="off">
				<?php if ( '' !== $value ) { ?>
					<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value ); ?></option>
				<?php } ?>
			</select>
		</div>
		<?php
	}

	/**
	 * Resolve a manifest field description through the label catalog.
	 *
	 * Manifest descriptions may be literal text or a label-catalog key (e.g.
	 * 'econt.holiday_delivery_day.desc'); CarrierFieldLabels::get() returns
	 * the input unchanged on a catalog miss, so both cases pass through.
	 *
	 * @param array $field Manifest field descriptor.
	 * @return string Resolved description ('' when none).
	 */
	private function resolve_field_description( array $field ): string {
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';

		return '' !== $description ? CarrierFieldLabels::get( $description ) : '';
	}

	/**
	 * Render the BoxNow COD gate checkbox.
	 *
	 * Plugin-local, deliberately NOT manifest-driven: `cod_enabled` never
	 * reaches a carrier wire body. It is a plugin-side safety gate consumed by
	 * ShipBGShippingMethod, which forces payment_mode back to 'prepaid' when
	 * the merchant has no BoxNow COD contract (BoxNow rejects ineligible COD
	 * shipments with error P411). Because it is not a carrier option, the
	 * backend manifest does not list it — it is hand-rendered here with its
	 * legacy data-setting key.
	 *
	 * @param string $env_prefix Environment prefix.
	 * @param array  $defaults   Saved default values (storage-keyed).
	 * @return void
	 */
	private function render_boxnow_cod_gate_row( string $env_prefix, array $defaults ): void {
		$value      = isset( $defaults['cod_enabled'] ) ? (string) $defaults['cod_enabled'] : '0';
		$is_checked = '' !== $value && '0' !== $value;
		$input_id   = $this->field_input_id( 'boxnow', $env_prefix, 'cod-enabled' );
		?>
		<tr>
			<th scope="row">
				<?php esc_html_e( 'Cash on Delivery', 'shipbg-for-woocommerce' ); ?>
			</th>
			<td>
				<label>
					<input
						type="checkbox"
						id="<?php echo esc_attr( $input_id ); ?>"
						class="shipbg-setting-field"
						data-setting="cod_enabled"
							value="1"
							autocomplete="off"
							<?php checked( $is_checked ); ?>
						/>
					<?php esc_html_e( 'Enable COD for BoxNow (requires BoxNow contract with COD)', 'shipbg-for-woocommerce' ); ?>
				</label>
			</td>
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
					'description'   => __( 'Default options applied to all PostOne shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'direx':
				return array(
					'wrapper_class' => 'shipbg-direx-defaults',
					'title'         => __( 'Direx Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Direx shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'speedy':
				return array(
					'wrapper_class' => 'shipbg-speedy-defaults',
					'title'         => __( 'Speedy Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Speedy shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'econt':
				return array(
					'wrapper_class' => 'shipbg-econt-defaults',
					'title'         => __( 'Econt Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Econt shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => '',
				);
			case 'sameday':
				return array(
					'wrapper_class' => 'shipbg-sameday-defaults',
					'title'         => __( 'Sameday Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Sameday shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			case 'pigeon':
				return array(
					'wrapper_class' => 'shipbg-pigeon-defaults',
					'title'         => __( 'Pigeon Shipment Defaults', 'shipbg-for-woocommerce' ),
					'description'   => __( 'Default options applied to all Pigeon shipments. These can be overridden per order.', 'shipbg-for-woocommerce' ),
					'table_style'   => 'margin: 0;',
				);
			default:
				return array();
		}
	}

	/**
	 * Normalize stored country-code values for selected options.
	 *
	 * @param mixed $value Raw country-code list.
	 * @return list<string>
	 */
	private static function normalise_country_code_list( $value ): array {
		$values = is_array( $value ) ? $value : explode( ',', (string) $value );
		$codes  = array();

		foreach ( $values as $country_code ) {
			if ( ! is_scalar( $country_code ) ) {
				continue;
			}

			$code = strtoupper( trim( (string) $country_code ) );
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Build the country options array for WooCommerce country selects.
	 *
	 * @return array<string, string>
	 */
	private function get_country_options(): array {
		if ( function_exists( 'WC' ) && WC() && WC()->countries ) {
			$countries = WC()->countries->get_countries();
			if ( is_array( $countries ) && ! empty( $countries ) ) {
				return array_map( 'strval', $countries );
			}
		}

		return array();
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
		} catch ( ApiException $api_exception ) {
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
