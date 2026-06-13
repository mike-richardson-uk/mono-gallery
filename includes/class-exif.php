<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Exif {

	/**
	 * Extract EXIF + IPTC metadata from an image file.
	 * Returns an array ready for insertion into wp_mono_photos.
	 */
	public static function extract( string $filepath ): array {
		$data = [
			'camera_make'   => '',
			'camera_model'  => '',
			'lens'          => '',
			'aperture'      => '',
			'shutter_speed' => '',
			'iso'           => '',
			'focal_length'  => '',
			'taken_date'    => null,
			'gps_lat'       => null,
			'gps_lng'       => null,
		];

		if ( ! function_exists( 'exif_read_data' ) ) {
			return $data;
		}

		$exif = @exif_read_data( $filepath, 'ANY_TAG', true );
		if ( ! $exif ) {
			return $data;
		}

		$ifd0 = $exif['IFD0']     ?? [];
		$sub  = $exif['EXIF']     ?? [];
		$gps  = $exif['GPS']      ?? [];

		$data['camera_make']  = $ifd0['Make']  ?? '';
		$data['camera_model'] = $ifd0['Model'] ?? '';

		// Lens — multiple possible tags across manufacturers.
		$data['lens'] = $sub['LensModel'] ?? $sub['UndefinedTag:0xA434'] ?? $sub['Lens'] ?? '';

		// Aperture (f-stop).
		if ( ! empty( $sub['FNumber'] ) ) {
			$data['aperture'] = 'f/' . self::fraction_to_float( $sub['FNumber'] );
		} elseif ( ! empty( $sub['ApertureValue'] ) ) {
			$data['aperture'] = 'f/' . round( 2 ** ( self::fraction_to_float( $sub['ApertureValue'] ) / 2 ), 1 );
		}

		// Shutter speed.
		if ( ! empty( $sub['ExposureTime'] ) ) {
			$val = $sub['ExposureTime'];
			if ( str_contains( $val, '/' ) ) {
				[ $n, $d ] = explode( '/', $val );
				$data['shutter_speed'] = $n == 1 ? "1/{$d}s" : round( $n / $d, 4 ) . 's';
			} else {
				$data['shutter_speed'] = $val . 's';
			}
		}

		$data['iso'] = $sub['ISOSpeedRatings'] ?? $sub['PhotographicSensitivity'] ?? '';

		if ( ! empty( $sub['FocalLength'] ) ) {
			$data['focal_length'] = self::fraction_to_float( $sub['FocalLength'] ) . 'mm';
		}

		// Date taken.
		$date_str = $sub['DateTimeOriginal'] ?? $sub['DateTimeDigitized'] ?? $ifd0['DateTime'] ?? '';
		if ( $date_str ) {
			$dt = DateTime::createFromFormat( 'Y:m:d H:i:s', $date_str );
			$data['taken_date'] = $dt ? $dt->format( 'Y-m-d H:i:s' ) : null;
		}

		// GPS.
		if ( ! empty( $gps['GPSLatitude'] ) && ! empty( $gps['GPSLongitude'] ) ) {
			$lat = self::gps_to_decimal( $gps['GPSLatitude'],  $gps['GPSLatitudeRef']  ?? 'N' );
			$lng = self::gps_to_decimal( $gps['GPSLongitude'], $gps['GPSLongitudeRef'] ?? 'E' );
			if ( null !== $lat && null !== $lng ) {
				$data['gps_lat'] = $lat;
				$data['gps_lng'] = $lng;
			}
		}

		return array_map( 'trim', array_map( 'strval', array_filter( $data, fn( $v ) => null !== $v ) ) )
			+ array_filter( $data, fn( $v ) => null === $v );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	private static function fraction_to_float( string $val ): float {
		if ( str_contains( $val, '/' ) ) {
			[ $n, $d ] = explode( '/', $val, 2 );
			return $d != 0 ? round( $n / $d, 4 ) : 0.0;
		}
		return (float) $val;
	}

	private static function gps_to_decimal( array $parts, string $ref ): ?float {
		if ( count( $parts ) < 3 ) {
			return null;
		}
		$deg = self::fraction_to_float( $parts[0] );
		$min = self::fraction_to_float( $parts[1] );
		$sec = self::fraction_to_float( $parts[2] );
		$dec = $deg + ( $min / 60 ) + ( $sec / 3600 );
		return in_array( strtoupper( $ref ), [ 'S', 'W' ], true ) ? -$dec : $dec;
	}
}
