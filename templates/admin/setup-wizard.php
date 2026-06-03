<?php
/**
 * Setup Wizard Template
 *
 * @since 1.0.0
 * @package ShipBG\WooCommerce
 *
 * @var int  $step         Current wizard step number.
 * @var bool $is_connected Whether the merchant is already connected to the backend.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="shipbg-wizard" id="shipbg-wizard">
	<header class="shipbg-wizard-header">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipbg' ) ); ?>" class="shipbg-wizard-logo-link" aria-label="<?php esc_attr_e( 'ShipBG', 'shipbg-for-woocommerce' ); ?>">
			<svg class="shipbg-wizard-logo" viewBox="0 0 139 38" fill="none" xmlns="http://www.w3.org/2000/svg">
				<path d="M15.1667 35.2019C15.6861 35.5018 16.2753 35.6597 16.875 35.6597C17.4748 35.6597 18.0639 35.5018 18.5833 35.2019L30.5417 28.3686C31.0606 28.069 31.4915 27.6382 31.7914 27.1195C32.0912 26.6008 32.2494 26.0123 32.25 25.4132V11.7465C32.2494 11.1473 32.0912 10.5589 31.7914 10.0401C31.4915 9.52142 31.0606 9.09066 30.5417 8.79108L18.5833 1.95775C18.0639 1.65787 17.4748 1.5 16.875 1.5C16.2753 1.5 15.6861 1.65787 15.1667 1.95775L3.20833 8.79108C2.68945 9.09066 2.25847 9.52142 1.95862 10.0401C1.65878 10.5589 1.50061 11.1473 1.5 11.7465V25.4132C1.50061 26.0123 1.65878 26.6008 1.95862 27.1195C2.25847 27.6382 2.68945 28.069 3.20833 28.3686L15.1667 35.2019Z" stroke="#F97015" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
				<path d="M16.875 35.6632V18.5798" stroke="#F97015" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
				<path d="M1.99541 10.0382L16.875 18.5798L31.7546 10.0382" stroke="#F97015" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
				<path d="M9.1875 5.37441L24.5625 14.1723" stroke="#F97015" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
				<path d="M130.12 28.4718C128.776 28.4718 127.553 28.1732 126.452 27.5758C125.369 26.9598 124.501 26.0732 123.848 24.9158C123.213 23.7398 122.896 22.3118 122.896 20.6318V15.9278C122.896 13.4078 123.605 11.4758 125.024 10.1318C126.443 8.76916 128.365 8.08783 130.792 8.08783C133.2 8.08783 135.057 8.73183 136.364 10.0198C137.689 11.2892 138.352 13.0158 138.352 15.1998V15.3118H134.712V15.0878C134.712 14.3972 134.563 13.7718 134.264 13.2118C133.984 12.6518 133.555 12.2132 132.976 11.8958C132.397 11.5598 131.669 11.3918 130.792 11.3918C129.485 11.3918 128.459 11.7932 127.712 12.5958C126.965 13.3985 126.592 14.4905 126.592 15.8718V20.6878C126.592 22.0505 126.965 23.1518 127.712 23.9918C128.459 24.8132 129.504 25.2238 130.848 25.2238C132.192 25.2238 133.172 24.8692 133.788 24.1598C134.404 23.4505 134.712 22.5545 134.712 21.4718V21.1918H130.064V18.0558H138.352V28.0798H134.936V26.2038H134.432C134.301 26.5212 134.087 26.8572 133.788 27.2118C133.508 27.5665 133.079 27.8652 132.5 28.1078C131.921 28.3505 131.128 28.4718 130.12 28.4718Z" fill="#F97015"/>
				<path d="M104.19 28.0798V24.8318H106.766V11.7278H104.19V8.47983H114.27C115.465 8.47983 116.501 8.68516 117.378 9.09583C118.274 9.48783 118.965 10.0572 119.45 10.8038C119.954 11.5318 120.206 12.4092 120.206 13.4358V13.7158C120.206 14.6118 120.038 15.3492 119.702 15.9278C119.366 16.4878 118.965 16.9265 118.498 17.2438C118.05 17.5425 117.621 17.7572 117.21 17.8878V18.3918C117.621 18.5038 118.069 18.7185 118.554 19.0358C119.04 19.3345 119.45 19.7732 119.786 20.3518C120.141 20.9305 120.318 21.6865 120.318 22.6198V22.8998C120.318 23.9825 120.066 24.9158 119.562 25.6998C119.058 26.4652 118.358 27.0532 117.462 27.4638C116.585 27.8745 115.558 28.0798 114.382 28.0798H104.19ZM110.462 24.7198H113.934C114.737 24.7198 115.381 24.5238 115.866 24.1318C116.37 23.7398 116.622 23.1798 116.622 22.4518V22.1718C116.622 21.4438 116.38 20.8838 115.894 20.4918C115.409 20.0998 114.756 19.9038 113.934 19.9038H110.462V24.7198ZM110.462 16.5438H113.878C114.644 16.5438 115.269 16.3478 115.754 15.9558C116.258 15.5638 116.51 15.0225 116.51 14.3318V14.0518C116.51 13.3425 116.268 12.8012 115.782 12.4278C115.297 12.0358 114.662 11.8398 113.878 11.8398H110.462V16.5438Z" fill="#F97015"/>
				<path d="M87.0069 33.6798V14.1918H90.4789V15.8718H90.9829C91.3002 15.3305 91.7949 14.8545 92.4669 14.4438C93.1389 14.0145 94.1002 13.7998 95.3509 13.7998C96.4709 13.7998 97.5069 14.0798 98.4589 14.6398C99.4109 15.1812 100.176 15.9838 100.755 17.0478C101.334 18.1118 101.623 19.3998 101.623 20.9118V21.3598C101.623 22.8718 101.334 24.1598 100.755 25.2238C100.176 26.2878 99.4109 27.0998 98.4589 27.6598C97.5069 28.2012 96.4709 28.4718 95.3509 28.4718C94.5109 28.4718 93.8015 28.3692 93.2229 28.1638C92.6629 27.9772 92.2055 27.7345 91.8509 27.4358C91.5149 27.1185 91.2442 26.8012 91.0389 26.4838H90.5349V33.6798H87.0069ZM94.2869 25.3918C95.3882 25.3918 96.2935 25.0465 97.0029 24.3558C97.7309 23.6465 98.0949 22.6198 98.0949 21.2758V20.9958C98.0949 19.6518 97.7309 18.6345 97.0029 17.9438C96.2749 17.2345 95.3695 16.8798 94.2869 16.8798C93.2042 16.8798 92.2989 17.2345 91.5709 17.9438C90.8429 18.6345 90.4789 19.6518 90.4789 20.9958V21.2758C90.4789 22.6198 90.8429 23.6465 91.5709 24.3558C92.2989 25.0465 93.2042 25.3918 94.2869 25.3918Z" fill="#151C28"/>
				<path d="M79.5694 28.0798V14.1918H83.0974V28.0798H79.5694ZM81.3334 12.5678C80.6987 12.5678 80.1574 12.3625 79.7094 11.9518C79.28 11.5412 79.0654 10.9998 79.0654 10.3278C79.0654 9.65583 79.28 9.1145 79.7094 8.70383C80.1574 8.29316 80.6987 8.08783 81.3334 8.08783C81.9867 8.08783 82.528 8.29316 82.9574 8.70383C83.3867 9.1145 83.6014 9.65583 83.6014 10.3278C83.6014 10.9998 83.3867 11.5412 82.9574 11.9518C82.528 12.3625 81.9867 12.5678 81.3334 12.5678Z" fill="#151C28"/>
				<path d="M62.3155 28.0798V8.47983H65.8435V15.8998H66.3475C66.4968 15.6012 66.7301 15.3025 67.0475 15.0038C67.3648 14.7052 67.7848 14.4625 68.3075 14.2758C68.8488 14.0705 69.5301 13.9678 70.3515 13.9678C71.4341 13.9678 72.3768 14.2198 73.1795 14.7238C74.0008 15.2092 74.6355 15.8905 75.0835 16.7678C75.5315 17.6265 75.7555 18.6345 75.7555 19.7918V28.0798H72.2275V20.0718C72.2275 19.0265 71.9661 18.2425 71.4435 17.7198C70.9395 17.1972 70.2115 16.9358 69.2595 16.9358C68.1768 16.9358 67.3368 17.2998 66.7395 18.0278C66.1421 18.7372 65.8435 19.7358 65.8435 21.0238V28.0798H62.3155Z" fill="#151C28"/>
				<path d="M52.027 28.4718C50.515 28.4718 49.1803 28.2012 48.023 27.6598C46.8657 27.1185 45.9603 26.3438 45.307 25.3358C44.6537 24.3278 44.327 23.1145 44.327 21.6958V20.9118H47.967V21.6958C47.967 22.8718 48.331 23.7585 49.059 24.3558C49.787 24.9345 50.7763 25.2238 52.027 25.2238C53.2963 25.2238 54.239 24.9718 54.855 24.4678C55.4897 23.9638 55.807 23.3198 55.807 22.5358C55.807 21.9945 55.6483 21.5558 55.331 21.2198C55.0323 20.8838 54.5843 20.6132 53.987 20.4078C53.4083 20.1838 52.699 19.9785 51.859 19.7918L51.215 19.6518C49.871 19.3532 48.7137 18.9798 47.743 18.5318C46.791 18.0652 46.0537 17.4585 45.531 16.7118C45.027 15.9652 44.775 14.9945 44.775 13.7998C44.775 12.6052 45.055 11.5878 45.615 10.7478C46.1937 9.88916 46.9963 9.23583 48.023 8.78783C49.0683 8.32116 50.291 8.08783 51.691 8.08783C53.091 8.08783 54.3323 8.3305 55.415 8.81583C56.5163 9.2825 57.375 9.99183 57.991 10.9438C58.6257 11.8772 58.943 13.0532 58.943 14.4718V15.3118H55.303V14.4718C55.303 13.7252 55.1537 13.1278 54.855 12.6798C54.575 12.2132 54.1643 11.8772 53.623 11.6718C53.0817 11.4478 52.4377 11.3358 51.691 11.3358C50.571 11.3358 49.7403 11.5505 49.199 11.9798C48.6763 12.3905 48.415 12.9598 48.415 13.6878C48.415 14.1732 48.5363 14.5838 48.779 14.9198C49.0403 15.2558 49.423 15.5358 49.927 15.7598C50.431 15.9838 51.075 16.1798 51.859 16.3478L52.503 16.4878C53.903 16.7865 55.1163 17.1692 56.143 17.6358C57.1883 18.1025 58.0003 18.7185 58.579 19.4838C59.1577 20.2492 59.447 21.2292 59.447 22.4238C59.447 23.6185 59.139 24.6732 58.523 25.5878C57.9257 26.4838 57.067 27.1932 55.947 27.7158C54.8457 28.2198 53.539 28.4718 52.027 28.4718Z" fill="#151C28"/>
			</svg>
		</a>
		<nav class="shipbg-wizard-steps" aria-label="<?php esc_attr_e( 'Setup steps', 'shipbg-for-woocommerce' ); ?>">
			<div class="<?php echo esc_attr( 1 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="1">
				<span class="shipbg-step-num">1</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Connect', 'shipbg-for-woocommerce' ); ?></span>
			</div>
			<div class="<?php echo esc_attr( 2 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="2">
				<span class="shipbg-step-num">2</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Sender', 'shipbg-for-woocommerce' ); ?></span>
			</div>
			<div class="<?php echo esc_attr( 3 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="3">
				<span class="shipbg-step-num">3</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Carriers', 'shipbg-for-woocommerce' ); ?></span>
			</div>
			<div class="<?php echo esc_attr( 4 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="4">
				<span class="shipbg-step-num">4</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Configure', 'shipbg-for-woocommerce' ); ?></span>
			</div>
			<div class="<?php echo esc_attr( 5 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="5">
				<span class="shipbg-step-num">5</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Checklist', 'shipbg-for-woocommerce' ); ?></span>
			</div>
			<div class="<?php echo esc_attr( 6 === $step ? 'shipbg-step-item is-active' : 'shipbg-step-item' ); ?>" data-step="6">
				<span class="shipbg-step-num">6</span>
				<span class="shipbg-step-label"><?php esc_html_e( 'Success', 'shipbg-for-woocommerce' ); ?></span>
			</div>
		</nav>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipbg' ) ); ?>" class="shipbg-wizard-exit">
			<?php esc_html_e( 'Exit wizard', 'shipbg-for-woocommerce' ); ?>
		</a>
	</header>

	<main class="shipbg-wizard-main">
		<!-- Step 1: Welcome & Connect -->
		<section class="shipbg-wizard-step" id="shipbg-step-1" style="<?php echo esc_attr( 1 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card">
				<h2><?php esc_html_e( 'Welcome to ShipBG', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'Let\'s connect your store to ShipBG so you can start shipping with the best Bulgarian carriers in minutes.', 'shipbg-for-woocommerce' ); ?>
				</p>

				<div class="shipbg-connect-box">
				<div class="shipbg-connect-status" id="shipbg-connect-status">
					<span class="shipbg-status-dot is-disconnected"></span>
					<span class="shipbg-status-text"><?php esc_html_e( 'Not connected', 'shipbg-for-woocommerce' ); ?></span>
				</div>
				<div id="shipbg-connection-notice" style="display:none;"></div>
				<button type="button" class="button button-primary button-hero" id="shipbg-connect">
						<?php esc_html_e( 'Connect to ShipBG', 'shipbg-for-woocommerce' ); ?>
					</button>
				</div>
			</div>
		</section>

		<!-- Step 2: Sender Address -->
		<section class="shipbg-wizard-step" id="shipbg-step-2" style="<?php echo esc_attr( 2 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card">
				<h2 id="shipbg-sender-heading"><?php esc_html_e( 'Let\'s get to know you', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'We\'ll use this address as the sender on all your shipments.', 'shipbg-for-woocommerce' ); ?>
				</p>

				<div class="shipbg-form-grid">
					<div class="shipbg-form-field">
						<label for="shipbg-sender-name"><?php esc_html_e( 'Name', 'shipbg-for-woocommerce' ); ?> <abbr title="required" class="required">*</abbr></label>
						<input type="text" id="shipbg-sender-name" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-company"><?php esc_html_e( 'Company', 'shipbg-for-woocommerce' ); ?></label>
						<input type="text" id="shipbg-sender-company" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-phone"><?php esc_html_e( 'Phone', 'shipbg-for-woocommerce' ); ?> <abbr title="required" class="required">*</abbr></label>
						<input type="tel" id="shipbg-sender-phone" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-email"><?php esc_html_e( 'Email', 'shipbg-for-woocommerce' ); ?></label>
						<input type="email" id="shipbg-sender-email" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-country-code"><?php esc_html_e( 'Country Code', 'shipbg-for-woocommerce' ); ?> <abbr title="required" class="required">*</abbr></label>
						<input type="text" id="shipbg-sender-country-code" class="shipbg-sender-input small-text" value="" maxlength="2" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-city"><?php esc_html_e( 'City', 'shipbg-for-woocommerce' ); ?> <abbr title="required" class="required">*</abbr></label>
						<input type="text" id="shipbg-sender-city" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-postal-code"><?php esc_html_e( 'Postal Code', 'shipbg-for-woocommerce' ); ?></label>
						<input type="text" id="shipbg-sender-postal-code" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-street"><?php esc_html_e( 'Street', 'shipbg-for-woocommerce' ); ?></label>
						<input type="text" id="shipbg-sender-street" class="shipbg-sender-input regular-text" value="" />
					</div>
					<div class="shipbg-form-field">
						<label for="shipbg-sender-street-number"><?php esc_html_e( 'Street Number', 'shipbg-for-woocommerce' ); ?></label>
						<input type="text" id="shipbg-sender-street-number" class="shipbg-sender-input regular-text" value="" />
					</div>
				</div>
			</div>
		</section>

		<!-- Step 3: Choose Carriers -->
		<section class="shipbg-wizard-step" id="shipbg-step-3" style="<?php echo esc_attr( 3 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card">
				<h2><?php esc_html_e( 'Choose your carriers', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'Select the carriers you plan to use. You can configure them in the next step.', 'shipbg-for-woocommerce' ); ?>
				</p>
				<div class="shipbg-carrier-grid" id="shipbg-carrier-selection"></div>
				<p class="shipbg-carrier-error" id="shipbg-carrier-selection-error" style="display:none;">
					<?php esc_html_e( 'Please select at least one carrier.', 'shipbg-for-woocommerce' ); ?>
				</p>
			</div>
		</section>

		<!-- Step 4: Configure Carriers -->
		<section class="shipbg-wizard-step" id="shipbg-step-4" style="<?php echo esc_attr( 4 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card">
				<h2><?php esc_html_e( 'Configure your carriers', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'Enter the credentials for each carrier. Click Test Connection to verify they work.', 'shipbg-for-woocommerce' ); ?>
				</p>
				<div id="shipbg-carrier-configs"></div>
				<p class="shipbg-carrier-error" id="shipbg-carrier-config-error" style="display:none;">
					<?php esc_html_e( 'Please configure at least one carrier with a successful test connection before continuing.', 'shipbg-for-woocommerce' ); ?>
				</p>
			</div>
		</section>

		<!-- Step 5: Preflight Check -->
		<section class="shipbg-wizard-step" id="shipbg-step-5" style="<?php echo esc_attr( 5 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card">
				<h2><?php esc_html_e( 'Almost there!', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'We\'re running a final check to make sure your store is ready to ship.', 'shipbg-for-woocommerce' ); ?>
				</p>
				<div class="shipbg-preflight-list" id="shipbg-preflight-list"></div>
				<div class="shipbg-preflight-blocks" id="shipbg-preflight-blocks" style="display:none;">
					<div class="notice notice-warning inline">
						<p>
							<strong><?php esc_html_e( 'Blocks checkout detected', 'shipbg-for-woocommerce' ); ?></strong> — 
							<?php esc_html_e( 'ShipBG currently supports the Classic checkout only. Please switch to the Classic checkout block or shortcode before going live.', 'shipbg-for-woocommerce' ); ?>
						</p>
					</div>
				</div>

				<div class="shipbg-rate-verification" id="shipbg-rate-verification">
					<h3 class="shipbg-rate-verification-heading"><?php esc_html_e( 'Live rate verification', 'shipbg-for-woocommerce' ); ?></h3>
					<p class="shipbg-rate-verification-desc">
						<?php esc_html_e( 'We\'re running real shipping-rate calculations against every carrier you just configured to make sure your checkout will work for customers. We hit each carrier\'s API from your sender address to a domestic, an EU and an international destination — the same path your checkout takes, so anything you see here is what your customers would experience.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<div class="shipbg-rate-verification-list" id="shipbg-rate-verification-list">
						<p class="shipbg-rate-verification-status"><?php esc_html_e( 'Calculating rates...', 'shipbg-for-woocommerce' ); ?></p>
					</div>
					<p class="shipbg-rate-verification-empty" id="shipbg-rate-verification-empty" style="display:none;color:#b32d2e;">
						<?php esc_html_e( 'No carrier returned a rate. Fix the errors above and click "Run again" before continuing.', 'shipbg-for-woocommerce' ); ?>
					</p>
					<p>
						<button type="button" class="button" id="shipbg-rate-verification-rerun"><?php esc_html_e( 'Run again', 'shipbg-for-woocommerce' ); ?></button>
					</p>
					<details class="shipbg-rate-verification-debug">
						<summary><?php esc_html_e( 'Debug — raw request &amp; response (for support)', 'shipbg-for-woocommerce' ); ?></summary>
						<pre class="shipbg-rate-verification-debug-body" id="shipbg-rate-verification-debug"></pre>
					</details>
				</div>
			</div>
		</section>

		<!-- Step 6: Success -->
		<section class="shipbg-wizard-step" id="shipbg-step-6" style="<?php echo esc_attr( 6 !== $step ? 'display:none;' : '' ); ?>">
			<div class="shipbg-step-card shipbg-step-success">
				<div class="shipbg-success-icon"></div>
				<h2><?php esc_html_e( 'You\'re all set!', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="shipbg-step-desc">
					<?php esc_html_e( 'Your store is ready to ship with ShipBG. Test your checkout and create a test label to make sure everything works perfectly.', 'shipbg-for-woocommerce' ); ?>
				</p>

				<div class="shipbg-success-actions">
					<a href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" class="button button-secondary">
						<?php esc_html_e( 'View Store', 'shipbg-for-woocommerce' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=shop_order' ) ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Go to Orders', 'shipbg-for-woocommerce' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipbg' ) ); ?>" class="button button-secondary">
						<?php esc_html_e( 'ShipBG Settings', 'shipbg-for-woocommerce' ); ?>
					</a>
				</div>
				<div class="shipbg-wizard-actions shipbg-wizard-finish-wrap">
					<button type="button" class="button button-primary" id="shipbg-wizard-finish"><?php esc_html_e( 'Finish & Go to Settings', 'shipbg-for-woocommerce' ); ?></button>
				</div>
			</div>
		</section>
	</main>

	<footer class="shipbg-wizard-footer">
		<a href="https://shipbg.com/contacts" target="_blank" class="shipbg-callback-link">
			<?php esc_html_e( 'Stuck? Request a callback', 'shipbg-for-woocommerce' ); ?>
		</a>
		<div class="shipbg-wizard-nav">
			<button type="button" class="button" id="shipbg-wizard-back"><?php esc_html_e( 'Back', 'shipbg-for-woocommerce' ); ?></button>
			<button type="button" class="button button-primary" id="shipbg-wizard-next"><?php esc_html_e( 'Next', 'shipbg-for-woocommerce' ); ?></button>
		</div>
	</footer>
</div>
