/**
 * ShipBG for WooCommerce - Main Entry Point.
 *
 * @package ShipBG\WooCommerce
 */

// Import the shared extensibility surface first: classic and block scripts read it at load.
import '../assets/js/utils/extensibility.js';
import '../assets/js/utils/pickup-locality.js';

// Import admin scripts.
import '../assets/js/admin/settings.js';

// Import checkout scripts.
import '../assets/js/checkout/classic-checkout.js';

// Import block scripts.
import '../assets/js/blocks/checkout-block.js';

// Import styles.
import '../assets/css/admin/admin.css';
import '../assets/css/frontend/checkout.css';
import '../assets/css/frontend/tracking.css';
