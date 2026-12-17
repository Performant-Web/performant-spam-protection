<?php
/**
 * Site Health → Info: our section (SPEC §6 F7, CORE C8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Adds "Performant Spam Protection" to Site Health's Info tab from the same facts as the Copy
 * diagnostics block, so both say the same thing. Runs only when Site Health asks for its info.
 */
final class SiteHealth {

	public const SECTION = 'performant-spam-protection';

	/**
	 * Hook in, from Plugin::boot(), in admin only.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
	}

	/**
	 * Add our section.
	 *
	 * @param mixed $info Site Health's sections.
	 * @return array<string, mixed>
	 */
	public static function add_section( $info ): array {
		$info      = is_array( $info ) ? $info : array();
		$collected = Diagnostics::collect();
		$fields    = array();
		foreach ( $collected['facts']['Performant Spam Protection'] as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$fields['problems']    = array(
			'label' => 'Problems',
			'value' => $collected['problems'] ? implode( ' ', $collected['problems'] ) : 'None found.',
		);
		$info[ self::SECTION ] = array(
			'label'  => 'Performant Spam Protection',
			'fields' => $fields,
		);
		return $info;
	}
}
