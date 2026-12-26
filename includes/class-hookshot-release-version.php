<?php

/**
 * Orders Compass release versions: `YY.M.D` is a day's final, `YY.M.D-MINS` (or the legacy
 * `YY.M.D.MINS`) a candidate built MINS minutes into that UTC day.
 *
 * version_compare() cannot do this: it ranks 26.12.26 below 26.12.26-29, which would refuse a day's
 * final over that day's candidate.
 */
class Hookshot_Release_Version {

	/**
	 * True only when both versions parse and $release is certainly the earlier build:
	 * an earlier day, or on the same day a candidate with a lower minute than the installed candidate.
	 *
	 * A final carries no minute, and it can be built before or after that day's candidates (the
	 * nightly job may start just past midnight UTC), so a same-day final and candidate have no
	 * known order and neither counts as older.
	 */
	public static function is_older( string $release, string $installed ): bool {
		$release_parts   = self::parse( $release );
		$installed_parts = self::parse( $installed );

		$isUnordered = null === $release_parts || null === $installed_parts;
		if ( $isUnordered ) {
			return false;
		}

		$isSameDay = $release_parts['day'] === $installed_parts['day'];
		if ( ! $isSameDay ) {
			return $release_parts['day'] < $installed_parts['day'];
		}

		$areBothCandidates = null !== $release_parts['minute'] && null !== $installed_parts['minute'];
		return $areBothCandidates && $release_parts['minute'] < $installed_parts['minute'];
	}

	/** @return array{day: int[], minute: int|null}|null Null when the version is not a dated release. */
	private static function parse( string $version ): ?array {
		$isDated = 1 === preg_match( '/\Av?(\d{2})\.(\d{1,2})\.(\d{1,2})(?:[-.](\d{1,4}))?\z/i', trim( $version ), $parts );
		if ( ! $isDated || ! checkdate( (int) $parts[2], (int) $parts[3], 2000 + (int) $parts[1] ) ) {
			return null;
		}

		return [
			'day'    => [ (int) $parts[1], (int) $parts[2], (int) $parts[3] ],
			'minute' => isset( $parts[4] ) ? (int) $parts[4] : null,
		];
	}
}
