<?php
/**
 * UnitConverter file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Converts WooCommerce configured units to ShipBG base units.
 */
class UnitConverter {

	private const WEIGHT_TO_KG = array(
		'kg'  => 1.0,
		'g'   => 0.001,
		'lbs' => 0.453592,
		'oz'  => 0.0283495,
	);

	private const DIMENSION_TO_CM = array(
		'cm' => 1.0,
		'm'  => 100.0,
		'mm' => 0.1,
		'in' => 2.54,
		'yd' => 91.44,
	);

	/**
	 * WooCommerce configured weight unit.
	 *
	 * @var string
	 */
	private string $weight_unit;

	/**
	 * WooCommerce configured dimension unit.
	 *
	 * @var string
	 */
	private string $dimension_unit;

	/**
	 * Weight unit conversion factor from WooCommerce unit to kilograms.
	 *
	 * @var float
	 */
	private float $weight_factor;

	/**
	 * Dimension unit conversion factor from WooCommerce unit to centimeters.
	 *
	 * @var float
	 */
	private float $dimension_factor;

	/**
	 * Initialize unit settings and conversion factors.
	 */
	public function __construct() {
		$this->weight_unit    = strtolower( (string) get_option( 'woocommerce_weight_unit', 'kg' ) );
		$this->dimension_unit = strtolower( (string) get_option( 'woocommerce_dimension_unit', 'cm' ) );

		$this->weight_factor    = self::WEIGHT_TO_KG[ $this->weight_unit ] ?? 1.0;
		$this->dimension_factor = self::DIMENSION_TO_CM[ $this->dimension_unit ] ?? 1.0;
	}

	/**
	 * Convert weight value to kilograms.
	 *
	 * @param float $value Weight value in WooCommerce configured unit.
	 *
	 * @return float
	 */
	public function weight_to_kg( float $value ): float {
		return round( $value * $this->weight_factor, 3 );
	}

	/**
	 * Convert dimension value to centimeters.
	 *
	 * @param float $value Dimension value in WooCommerce configured unit.
	 *
	 * @return float
	 */
	public function dimension_to_cm( float $value ): float {
		return round( $value * $this->dimension_factor, 1 );
	}

	/**
	 * Convert parcel weight and dimensions to ShipBG base units.
	 *
	 * @param array<string, mixed> $parcel Parcel payload.
	 *
	 * @return array<string, mixed>
	 */
	public function convert_parcel( array $parcel ): array {
		if ( isset( $parcel['weight'] ) ) {
			$parcel['weight'] = $this->weight_to_kg( (float) $parcel['weight'] );
		}

		foreach ( array( 'length', 'width', 'height' ) as $dim ) {
			if ( isset( $parcel[ $dim ] ) ) {
				$parcel[ $dim ] = $this->dimension_to_cm( (float) $parcel[ $dim ] );
			}
		}

		return $parcel;
	}

	/**
	 * Determine whether conversion is needed for current store units.
	 *
	 * @return bool
	 */
	public function needs_conversion(): bool {
		return 1.0 !== $this->weight_factor || 1.0 !== $this->dimension_factor;
	}

	/**
	 * Get current WooCommerce weight unit.
	 *
	 * @return string
	 */
	public function get_weight_unit(): string {
		return $this->weight_unit;
	}

	/**
	 * Get current WooCommerce dimension unit.
	 *
	 * @return string
	 */
	public function get_dimension_unit(): string {
		return $this->dimension_unit;
	}
}
