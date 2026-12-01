<?php

namespace SplitPay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CurrencyHelper {

	private static array $zeroDecimal = [
		'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW',
		'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF',
		'XOF', 'XPF',
	];

	private static array $threeDecimal = [
		'BHD', 'JOD', 'KWD', 'OMR', 'TND',
	];

	/**
	 * Normalize a configured percentage without silently coercing malformed,
	 * non-finite, negative, or over-100 input into payable economics.
	 *
	 * @param mixed $value Raw database/filter/form value.
	 * @return float|null Inclusive 0..100 percentage, or null when invalid.
	 */
	public static function normalizePercentage( $value ): ?float {
		if ( is_bool( $value ) || ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) ) ) {
			return null;
		}
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( $value === '' || ! is_numeric( $value ) ) {
				return null;
			}
		}
		$percentage = (float) $value;
		if ( ! is_finite( $percentage ) || $percentage < 0.0 || $percentage > 100.0 ) {
			return null;
		}
		return $percentage;
	}

	public static function toStripeAmount( float $total, string $currency ): int {
		$currency = strtoupper( trim( $currency ) );

		if ( in_array( $currency, self::$zeroDecimal, true ) ) {
			return (int) round( $total );
		}

		if ( in_array( $currency, self::$threeDecimal, true ) ) {
			return (int) round( $total * 1000 );
		}

		return (int) round( $total * 100 );
	}

	/**
	 * Inverse of toStripeAmount(): convert a Stripe minor-unit amount back
	 * to a major-unit float for display (3.8.0 — used by the vendor /
	 * customer transaction emails).
	 *
	 * @param int    $amount   Amount in Stripe minor units.
	 * @param string $currency ISO currency code.
	 * @return float
	 */
	public static function fromStripeAmount( int $amount, string $currency ): float {
		$currency = strtoupper( trim( $currency ) );

		if ( in_array( $currency, self::$zeroDecimal, true ) ) {
			return (float) $amount;
		}

		if ( in_array( $currency, self::$threeDecimal, true ) ) {
			return $amount / 1000;
		}

		return $amount / 100;
	}
}
