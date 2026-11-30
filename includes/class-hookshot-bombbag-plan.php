<?php

/**
 * Decides what the bombbag_subscribe bridge does with one incoming payload, without touching
 * the database: create a subscriber, add an existing one to the list, report that they are
 * already on it, or skip. Hookshot_Bridges::bridge_bombbag() applies the decision.
 *
 * An existing subscriber's status is never part of the decision, so someone who unsubscribed
 * stays unsubscribed (Bomb Bag only sends to active subscribers).
 */
class Hookshot_Bombbag_Plan {

	/**
	 * @param array      $payload  Incoming webhook payload.
	 * @param array      $config   Bridge config: email_field, first_name_field, last_name_field,
	 *                             name_field, consent_field, skip_values, source, tag_fields, list_id.
	 * @param array|null $existing Existing subscriber row (id, status) for the email, or null.
	 * @param bool       $on_list  Whether the existing subscriber is already on list_id.
	 */
	public static function decide( array $payload, array $config, $existing, $on_list ) {
		$email = self::normalize_email( self::field( $payload, $config['email_field'] ?? 'email' ) );

		$hasNoEmail = '' === $email;
		if ( $hasNoEmail ) {
			return [ 'action' => 'skip', 'reason' => 'no_email' ];
		}

		$isOptedOut = self::is_skipped_by_consent( $payload, $config );
		if ( $isOptedOut ) {
			return [ 'action' => 'skip', 'reason' => 'opt_out' ];
		}

		$tags    = self::tags( $payload, $config );
		$list_id = empty( $config['list_id'] ) ? null : (int) $config['list_id'];

		$isNew = empty( $existing );
		if ( $isNew ) {
			return [
				'action'     => 'create',
				'subscriber' => self::new_subscriber( $email, $payload, $config ),
				'list_id'    => $list_id,
				'tags'       => $tags,
			];
		}

		$subscriber_id = (int) $existing['id'];

		$needsList = null !== $list_id && ! $on_list;
		if ( $needsList ) {
			return [ 'action' => 'add_to_list', 'subscriber_id' => $subscriber_id, 'list_id' => $list_id, 'tags' => $tags ];
		}

		return [ 'action' => 'already_on_list', 'subscriber_id' => $subscriber_id, 'tags' => $tags ];
	}

	public static function normalize_email( $value ) {
		return is_string( $value ) ? strtolower( trim( $value ) ) : '';
	}

	private static function is_skipped_by_consent( array $payload, array $config ) {
		$hasConsentRule = ! empty( $config['consent_field'] ) && ! empty( $config['skip_values'] );
		if ( ! $hasConsentRule ) {
			return false;
		}

		$consent = self::field( $payload, $config['consent_field'] );

		return is_string( $consent ) && in_array( $consent, (array) $config['skip_values'], true );
	}

	private static function new_subscriber( $email, array $payload, array $config ) {
		$first = (string) ( self::field( $payload, $config['first_name_field'] ?? 'first_name' ) ?? '' );
		$last  = (string) ( self::field( $payload, $config['last_name_field'] ?? 'last_name' ) ?? '' );

		$shouldSplitName = '' === $first && '' === $last && ! empty( $config['name_field'] );
		if ( $shouldSplitName ) {
			$full  = trim( (string) ( self::field( $payload, $config['name_field'] ) ?? '' ) );
			$parts = preg_split( '/\s+/', $full, 2 );
			$first = $parts[0] ?? '';
			$last  = $parts[1] ?? '';
		}

		$subscriber = [ 'email' => $email, 'first_name' => $first, 'last_name' => $last ];

		$hasSource = ! empty( $config['source'] );
		if ( $hasSource ) {
			$subscriber['source'] = (string) $config['source'];
		}

		return $subscriber;
	}

	private static function tags( array $payload, array $config ) {
		$tags = [];

		foreach ( (array) ( $config['tag_fields'] ?? [] ) as $tag_field ) {
			$value = self::field( $payload, $tag_field );

			$hasValue = is_scalar( $value ) && '' !== trim( (string) $value );
			if ( $hasValue ) {
				$tags[] = $tag_field . ':' . trim( (string) $value );
			}
		}

		return $tags;
	}

	/** A payload value by key, or by dot path for nested keys. */
	private static function field( array $payload, $path ) {
		$current = $payload;

		foreach ( explode( '.', (string) $path ) as $segment ) {
			$isAccessible = is_array( $current ) && array_key_exists( $segment, $current );
			if ( ! $isAccessible ) {
				return null;
			}
			$current = $current[ $segment ];
		}

		return $current;
	}
}
