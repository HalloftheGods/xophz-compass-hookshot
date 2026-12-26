<?php

class Hookshot_Bridges {

	private static $registered_bridges = [];

	public function init() {
		add_action( 'init', [ $this, 'register_default_bridges' ], 20 );
		add_action( 'xophz_hookshot_incoming', [ $this, 'route_incoming' ], 10, 2 );
		add_filter( 'compass_abilities_registry', [ $this, 'register_hookshot_abilities' ] );
		add_action( 'wp_abilities_init', [ $this, 'register_wp_abilities' ] );
	}

	public function register_hookshot_abilities( $abilities ) {
		if ( ! is_array( $abilities ) ) {
			$abilities = [];
		}

		$abilities[] = [
			'id'          => 'compass/trigger_hookshot_deploy',
			'name'        => 'Trigger Hookshot Deployment',
			'plugin'      => 'xophz-compass-hookshot',
			'category'    => 'DevOps',
			'description' => 'Triggers an automated GitHub deployment/update via Hookshot bridge.',
			'parameters'  => [
				'plugin_slug' => [ 'type' => 'string', 'required' => true, 'description' => 'Target plugin or theme slug' ],
				'version'     => [ 'type' => 'string', 'required' => false, 'description' => 'Target release tag' ],
			],
		];

		$abilities[] = [
			'id'          => 'compass/list_webhooks',
			'name'        => 'List Active Hookshot Webhooks',
			'plugin'      => 'xophz-compass-hookshot',
			'category'    => 'DevOps',
			'description' => 'Retrieves all registered webhook endpoints and integration bridges.',
			'parameters'  => [],
		];

		return $abilities;
	}

	public function register_wp_abilities() {
		if ( function_exists( 'wp_register_ability' ) ) {
			wp_register_ability( 'compass/trigger_hookshot_deploy', [
				'label'       => __( 'Trigger Hookshot Deployment', 'xophz-compass-hookshot' ),
				'description' => __( 'Triggers automated deployment via Hookshot.', 'xophz-compass-hookshot' ),
				'category'    => 'devops',
			] );

			wp_register_ability( 'compass/list_webhooks', [
				'label'       => __( 'List Active Webhooks', 'xophz-compass-hookshot' ),
				'description' => __( 'Lists active webhooks and bridges.', 'xophz-compass-hookshot' ),
				'category'    => 'devops',
			] );
		}
	}

	public function register_default_bridges() {
		self::register( 'questbook_contact', [
			'name'        => 'Questbook CRM',
			'description' => 'Auto-create or update a Questbook contact from incoming payload.',
			'icon'        => 'fad fa-address-book',
			'category'    => 'CRM',
			'fields'      => [ 'email', 'name', 'phone', 'source' ],
			'handler'     => [ $this, 'bridge_questbook' ],
		] );

		self::register( 'bombbag_subscribe', [
			'name'        => 'Bomb Bag Subscribe',
			'description' => 'Auto-subscribe an email to a Bomb Bag list from incoming payload.',
			'icon'        => 'fad fa-envelope',
			'category'    => 'MA',
			'fields'      => [ 'email', 'first_name', 'last_name', 'name_field', 'consent_field', 'skip_values', 'source', 'tag_fields', 'list_id' ],
			'handler'     => [ $this, 'bridge_bombbag' ],
		] );

		self::register( 'xp_grant', [
			'name'        => 'XP Grant',
			'description' => 'Award XP to a user based on incoming payload.',
			'icon'        => 'fad fa-star',
			'category'    => 'LXP',
			'fields'      => [ 'user_id', 'xp_amount', 'reason' ],
			'handler'     => [ $this, 'bridge_xp' ],
		] );

		self::register( 'wp_action', [
			'name'        => 'Fire WP Action',
			'description' => 'Fire a custom WordPress action with the incoming payload.',
			'icon'        => 'fad fa-bolt',
			'category'    => 'ITSM',
			'fields'      => [ 'action_name' ],
			'handler'     => [ $this, 'bridge_wp_action' ],
		] );

		self::register( 'github_plugin_release', [
			'name'        => 'GitHub Plugin Release',
			'description' => 'Auto-update a plugin, mu-plugin, or theme when a GitHub release is published. Private repositories use the GitHub Token in Settings > Connectors.',
			'icon'        => 'fab fa-github',
			'category'    => 'DevOps',
			'fields'      => [ 'allowed_plugins', 'mu_plugins', 'allow_prereleases', 'allow_redeploy' ],
			'handler'     => [ $this, 'bridge_github_plugin_release' ],
		] );

		self::register( 'github_sponsors', [
			'name'        => 'GitHub Sponsors SaaS Gate',
			'description' => 'Sync GitHub Sponsor status to Gatekeeper and provision developer licenses.',
			'icon'        => 'fad fa-heart',
			'category'    => 'Monetization',
			'fields'      => [ 'default_tier', 'welcome_email' ],
			'handler'     => [ $this, 'bridge_github_sponsors' ],
		] );

		do_action( 'xophz_hookshot_register_bridges' );
	}

	public static function register( $slug, $config ) {
		self::$registered_bridges[ $slug ] = $config;
	}

	public static function get_registered() {
		return self::$registered_bridges;
	}

	public function route_incoming( $payload, $webhook_id ) {
		$enabled_bridges = get_post_meta( $webhook_id, 'hookshot_bridges', true );

		$hasNoBridges = empty( $enabled_bridges ) || ! is_array( $enabled_bridges );
		if ( $hasNoBridges ) {
			return [];
		}

		$bridge_config = get_post_meta( $webhook_id, 'hookshot_bridge_config', true ) ?: [];
		$results = [];

		foreach ( $enabled_bridges as $bridge_slug ) {
			$isRegistered = isset( self::$registered_bridges[ $bridge_slug ] );
			if ( ! $isRegistered ) {
				$results[ $bridge_slug ] = [ 'status' => 'skipped', 'details' => 'Bridge not registered.' ];
				continue;
			}

			$bridge = self::$registered_bridges[ $bridge_slug ];
			$config = $bridge_config[ $bridge_slug ] ?? [];

			$hasHandler = isset( $bridge['handler'] ) && is_callable( $bridge['handler'] );
			if ( $hasHandler ) {
				try {
					$res = call_user_func( $bridge['handler'], $payload, $webhook_id, $config );
					$results[ $bridge_slug ] = is_array( $res ) ? $res : [ 'status' => 'success', 'details' => 'Executed successfully.' ];
				} catch ( Throwable $e ) {
					$err_details = sprintf( "Bridge [%s] Error: %s in %s:%d", $bridge_slug, $e->getMessage(), $e->getFile(), $e->getLine() );
					error_log( $err_details );
					Hookshot_Notifier::notify_failure( $webhook_id, $err_details, 'Automated Bridge Engine' );
					// The exception text stays in the server log and the failure notification; the result is
					// stored in the webhook log and returned to the sender, so it carries a generic message.
					$results[ $bridge_slug ] = [ 'status' => 'error', 'details' => 'Bridge failed. See the server log or the failure notification.' ];
				}
			}
		}

		global $hookshot_last_bridge_results;
		$hookshot_last_bridge_results = $results;

		return $results;
	}

    public function bridge_questbook( $payload, $webhook_id, $config ) {
        global $wpdb;
        $table = $wpdb->prefix . 'xophz_qb_contacts';

        $tableExists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table;
        if ( ! $tableExists ) {
            return [ 'status' => 'skipped', 'details' => 'Questbook CRM Custom Tables not installed.' ];
        }

        $email_field = $config['email_field'] ?? 'email';
        $name_field = $config['name_field'] ?? 'name';
        $phone_field = $config['phone_field'] ?? 'phone';

        $email = self::extract_field( $payload, $email_field );

        $hasNoEmail = empty( $email );
        if ( $hasNoEmail ) {
            return [ 'status' => 'skipped', 'details' => 'No email field found in payload.' ];
        }

        $name = self::extract_field( $payload, $name_field ) ?: '';
        $phone = self::extract_field( $payload, $phone_field ) ?: '';
        
        $name_parts = explode(' ', $name, 2);
        $first_name = $name_parts[0] ?: 'New';
        $last_name = $name_parts[1] ?? 'Lead';

        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s LIMIT 1", sanitize_email($email) ) );

        if ( $existing ) {
            $contact_id = $existing->id;
            $update_data = [];
            if ( $name ) {
                $update_data['first_name'] = sanitize_text_field( $first_name );
                $update_data['last_name']  = sanitize_text_field( $last_name );
            }
            if ( $phone ) {
                $update_data['phone'] = sanitize_text_field( $phone );
            }
            if ( !empty($update_data) ) {
                $wpdb->update( $table, $update_data, ['id' => $contact_id] );
            }
            return [ 'status' => 'success', 'details' => "Updated Questbook contact ID {$contact_id} for {$email}." ];
        }

        $result = $wpdb->insert( $table, [
            'first_name'  => sanitize_text_field( $first_name ),
            'last_name'   => sanitize_text_field( $last_name ),
            'email'       => sanitize_email( $email ),
            'phone'       => sanitize_text_field( $phone ),
            'lead_status' => 'New Lead',
            'source'      => 'hookshot_webhook',
            'created_at'  => current_time( 'mysql' ),
        ] );

        if ( $result ) {
            $contact_id = $wpdb->insert_id;
            return [ 'status' => 'success', 'details' => "Created Questbook contact ID {$contact_id} for {$email}." ];
        }

        return [ 'status' => 'error', 'details' => 'Failed to create Questbook contact in custom table.' ];
    }

	public function bridge_bombbag( $payload, $webhook_id, $config ) {
		global $wpdb;

		$table = $wpdb->prefix . 'bomb_bag_subscribers';

		$tableExists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table;
		if ( ! $tableExists ) {
			return [ 'status' => 'skipped', 'details' => 'Bomb Bag subscribers table does not exist.' ];
		}

		$payload  = is_array( $payload ) ? $payload : [];
		$config   = is_array( $config ) ? $config : [];
		$email    = Hookshot_Bombbag_Plan::normalize_email( self::extract_field( $payload, $config['email_field'] ?? 'email' ) );
		$existing = null;
		$on_list  = false;

		$hasEmail = '' !== $email;
		if ( $hasEmail ) {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE email = %s", $email ), ARRAY_A );
		}

		$junction_table = $wpdb->prefix . 'bomb_bag_list_subscribers';
		$list_id        = (int) ( $config['list_id'] ?? 0 );

		$canCheckList = $existing && $list_id;
		if ( $canCheckList ) {
			$on_list = (bool) $wpdb->get_var( $wpdb->prepare(
				"SELECT 1 FROM {$junction_table} WHERE list_id = %d AND subscriber_id = %d",
				$list_id,
				(int) $existing['id']
			) );
		}

		$plan = Hookshot_Bombbag_Plan::decide( $payload, $config, $existing, $on_list );

		$isSkip = 'skip' === $plan['action'];
		if ( $isSkip ) {
			$reason = 'opt_out' === $plan['reason'] ? 'Buyer opted out of marketing email.' : 'No email field found in payload.';
			return [ 'status' => 'skipped', 'action' => 'skip', 'details' => $reason ];
		}

		$isCreate = 'create' === $plan['action'];
		if ( $isCreate ) {
			$row = [
				'email'      => sanitize_email( $plan['subscriber']['email'] ),
				'first_name' => sanitize_text_field( $plan['subscriber']['first_name'] ),
				'last_name'  => sanitize_text_field( $plan['subscriber']['last_name'] ),
				'status'     => 'active',
				'created_at' => current_time( 'mysql' ),
			];

			$hasSource = isset( $plan['subscriber']['source'] );
			if ( $hasSource ) {
				$row['source'] = sanitize_text_field( $plan['subscriber']['source'] );
			}

			$inserted = $wpdb->insert( $table, $row );
			if ( ! $inserted ) {
				return [ 'status' => 'error', 'action' => 'create', 'details' => 'Could not create Bomb Bag subscriber: ' . $wpdb->last_error ];
			}

			$plan['subscriber_id'] = (int) $wpdb->insert_id;
		}

		$subscriber_id = $plan['subscriber_id'];

		$needsListLink = in_array( $plan['action'], [ 'create', 'add_to_list' ], true ) && ! empty( $plan['list_id'] );
		if ( $needsListLink ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$junction_table} (list_id, subscriber_id) VALUES (%d, %d)",
				(int) $plan['list_id'],
				$subscriber_id
			) );
		}

		$this->attach_bombbag_tags( $subscriber_id, $plan['tags'] );

		$messages = [
			'create'          => "Subscribed {$email} to Bomb Bag (Subscriber ID: {$subscriber_id}).",
			'add_to_list'     => "Added existing subscriber {$email} (ID: {$subscriber_id}) to list {$list_id}.",
			'already_on_list' => "Email {$email} is already on the list.",
		];

		return [ 'status' => 'success', 'action' => $plan['action'], 'details' => $messages[ $plan['action'] ] ];
	}

	/** Creates each tag by name if missing and links it to the subscriber. */
	private function attach_bombbag_tags( $subscriber_id, array $tag_names ) {
		global $wpdb;

		$tags_table = $wpdb->prefix . 'bomb_bag_tags';
		$link_table = $wpdb->prefix . 'bomb_bag_subscriber_tags';

		$hasTagTables = $tag_names && $wpdb->get_var( "SHOW TABLES LIKE '{$tags_table}'" ) === $tags_table;
		if ( ! $hasTagTables ) {
			return;
		}

		foreach ( $tag_names as $tag_name ) {
			$name = sanitize_text_field( $tag_name );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$tags_table} (name) VALUES (%s)", $name ) );
			$tag_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tags_table} WHERE name = %s", $name ) );

			if ( $tag_id ) {
				$wpdb->query( $wpdb->prepare(
					"INSERT IGNORE INTO {$link_table} (tag_id, subscriber_id) VALUES (%d, %d)",
					$tag_id,
					(int) $subscriber_id
				) );
			}
		}
	}

	public function bridge_xp( $payload, $webhook_id, $config ) {
		$user_field = $config['user_field'] ?? 'user_id';
		$xp_field = $config['xp_field'] ?? 'xp_amount';
		$reason_field = $config['reason_field'] ?? 'reason';

		$user_id = (int) self::extract_field( $payload, $user_field );
		$xp_amount = (int) self::extract_field( $payload, $xp_field );

		$isInvalidGrant = empty( $user_id ) || empty( $xp_amount );
		if ( $isInvalidGrant ) {
			return [ 'status' => 'skipped', 'details' => 'Invalid user_id or xp_amount in payload.' ];
		}

		$reason = self::extract_field( $payload, $reason_field ) ?: 'Hookshot Webhook';

		do_action( 'xophz_xp_grant', $user_id, $xp_amount, $reason );
		return [ 'status' => 'success', 'details' => "Granted {$xp_amount} XP to User ID {$user_id} ({$reason})." ];
	}

	public function bridge_wp_action( $payload, $webhook_id, $config ) {
		$action_name = $config['action_name'] ?? '';

		$hasNoAction = empty( $action_name );
		if ( $hasNoAction ) {
			return [ 'status' => 'skipped', 'details' => 'No action_name configured.' ];
		}

		$is_safe_action = preg_match( '/^[a-z0-9_]+$/i', $action_name );
		if ( ! $is_safe_action ) {
			return [ 'status' => 'error', 'details' => "Unsafe action_name '{$action_name}'." ];
		}

		do_action( $action_name, $payload, $webhook_id );
		return [ 'status' => 'success', 'details' => "Fired WP Action '{$action_name}'." ];
	}

	public function bridge_github_plugin_release( $payload, $webhook_id, $config ) {
		// Raise execution time & memory limits for large ZIP package downloads (e.g. 80MB+)
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			@wp_raise_memory_limit( 'admin' );
		}

		$action = self::extract_field( $payload, 'action' ) ?: 'unknown';

		// Behavior flags come from the webhook's stored config. The payload may switch them on only when
		// this request's HMAC signature was verified (a webhook with no signing secret is unsigned, so
		// its payload is untrusted). Query parameters are never read: anyone who can reach the URL can set them.
		$isSignedRequest = Hookshot_Signature::was_verified( $webhook_id );

		$allow_prereleases = ! empty( $config['allow_prereleases'] ) && ( $config['allow_prereleases'] === '1' || $config['allow_prereleases'] === 'true' || $config['allow_prereleases'] === true );
		if ( $isSignedRequest && ! empty( $payload['allow_prereleases'] ) ) {
			$allow_prereleases = true;
		}

		$force_redeploy = ! empty( $config['allow_redeploy'] ) && ( $config['allow_redeploy'] === '1' || $config['allow_redeploy'] === 'true' || $config['allow_redeploy'] === true );
		if ( $isSignedRequest && ( ! empty( $payload['force'] ) || ! empty( $payload['redeploy'] ) ) ) {
			$force_redeploy = true;
		}

		// Step 1: Action Filtering - support both 'published' and 'released' events
		$trigger_actions = [ 'published', 'released' ];
		if ( $allow_prereleases ) {
			$trigger_actions[] = 'prereleased';
		}

		if ( ! in_array( $action, $trigger_actions, true ) ) {
			$action_descriptions = [
				'created'     => 'Release draft/record created in GitHub',
				'edited'      => 'Release details modified in GitHub',
				'released'    => 'Release published or promoted from pre-release in GitHub',
				'deleted'     => 'Release removed from GitHub',
				'prereleased' => 'Pre-release published in GitHub (enable allow_prereleases to deploy)',
				'unpublished' => 'Release unpublished in GitHub',
			];
			$desc = $action_descriptions[ $action ] ?? "GitHub release event '{$action}'";
			return [
				'status'  => 'skipped',
				'step'    => 'filter_action',
				'action'  => $action,
				'details' => "Step skipped: {$desc}. Updates trigger on 'published' or 'released' events.",
			];
		}

		$repo_name = self::extract_field( $payload, 'repository.name' );
		if ( empty( $repo_name ) ) {
			return [
				'status'  => 'skipped',
				'step'    => 'validate_payload',
				'details' => 'Missing repository name in payload.',
			];
		}

		$slug = strtolower( $repo_name );

		$release = (object) ( self::extract_field( $payload, 'release' ) ?: [] );
		if ( empty( $release ) ) {
			return [
				'status'  => 'skipped',
				'step'    => 'validate_payload',
				'details' => 'Missing release object in payload.',
				'slug'    => $slug,
			];
		}

		$release_tag = $release->tag_name ?? $release->name ?? 'unknown';

		// Step 1b: Release State Guard - skip drafts and unapproved pre-releases
		if ( ! empty( $release->draft ) ) {
			return [
				'status'      => 'skipped',
				'step'        => 'filter_draft',
				'details'     => "Step skipped: Release '{$release_tag}' is marked as a draft.",
				'slug'        => $slug,
				'release_tag' => $release_tag,
			];
		}

		if ( ! empty( $release->prerelease ) && ! $allow_prereleases ) {
			return [
				'status'      => 'skipped',
				'step'        => 'filter_prerelease',
				'details'     => "Step skipped: Release '{$release_tag}' is marked as a pre-release. Promote to a full release on GitHub or enable 'allow_prereleases' to deploy.",
				'slug'        => $slug,
				'release_tag' => $release_tag,
			];
		}

		// Step 2: Transient Deduplication Lock (60-second window per release tag)
		if ( ! empty( $slug ) && ! empty( $release_tag ) ) {
			$lock_key = 'xophz_gh_rel_lock_' . md5( $slug . '_' . $release_tag );
			if ( ! $force_redeploy && get_transient( $lock_key ) ) {
				return [
					'status'      => 'skipped',
					'step'        => 'deduplication',
					'details'     => "Step skipped: Duplicate release update request for {$slug} @ {$release_tag} received within lock window.",
					'slug'        => $slug,
					'release_tag' => $release_tag,
				];
			}
			set_transient( $lock_key, time(), 60 );
		}

		// Step 2b: One install per slug at a time on this host. The transient above is stored per site, so
		// two sites of a network that both receive this repository's release events could not see each
		// other and installed into the one shared directory at once (2026-10-26: xophz-compass-xp left as a
		// half-copied skeleton, seven sites fatal). The flock is held by $install_lock until this method
		// returns, on every path; a run that waited sees the version the earlier run installed.
		$install_lock = Hookshot_Install_Lock::acquire( $slug );
		if ( is_wp_error( $install_lock ) ) {
			return [
				'status'      => $install_lock->get_error_code() === 'install_locked' ? 'skipped' : 'error',
				'step'        => 'install_lock',
				'details'     => 'Step skipped: ' . $install_lock->get_error_message(),
				'slug'        => $slug,
				'release_tag' => $release_tag,
			];
		}

		// Optional filter to only update specific plugins if configured
		$allowed_plugins = $config['allowed_plugins'] ?? '';
		if ( ! empty( $allowed_plugins ) ) {
			$allowed_list = array_map( 'trim', explode( ',', $allowed_plugins ) );
			if ( ! in_array( $repo_name, $allowed_list, true ) && ! in_array( $slug, $allowed_list, true ) ) {
				return [
					'status'  => 'skipped',
					'step'    => 'allowed_plugins',
					'details' => "Repository '{$repo_name}' is not in allowed plugins list ({$allowed_plugins}).",
					'slug'    => $slug,
				];
			}
		}
		
		$is_private = self::extract_field( $payload, 'repository.private' );

		$github_token = Hookshot_Connectors::get_key( Hookshot_Connectors::GITHUB_TOKEN );

		if ( $is_private && empty( $github_token ) ) {
			return [
				'status'  => 'error',
				'details' => "Repository '{$repo_name}' is private, but no GitHub token is configured. Set the GitHub Token connector in Settings > Connectors.",
				'slug'    => $slug,
			];
		}

		$download_url = '';
		$assets = $release->assets ?? [];
		if ( ! empty( $assets ) ) {
			foreach ( $assets as $asset ) {
				$asset = (object) $asset;
				if ( substr( $asset->name ?? '', -4 ) === '.zip' ) {
					// Use API asset URL for private repos with auth token; browser_download_url for public repos
					$download_url = ( $is_private && ! empty( $github_token ) ) ? $asset->url : $asset->browser_download_url;
					break;
				}
			}
		}

		// Strict check: Only proceed if official packaged release zip asset exists
		if ( empty( $download_url ) ) {
			return [
				'status'      => 'skipped',
				'details'     => "No release ZIP asset found for repository '{$repo_name}'.",
				'slug'        => $slug,
				'release_tag' => $release_tag,
			];
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( file_exists( ABSPATH . 'wp-admin/includes/class-wp-upgrader.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( file_exists( ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		}
		if ( file_exists( ABSPATH . 'wp-admin/includes/class-theme-upgrader.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-theme-upgrader.php';
		}

		WP_Filesystem();
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$wp_filesystem = new WP_Filesystem_Direct( null );
		}

		// Detect whether target release is a WordPress mu-plugin, theme, or regular plugin
		$mu_plugin_dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
		$theme_root    = function_exists( 'get_theme_root' ) ? get_theme_root() : WP_CONTENT_DIR . '/themes';

		$mu_plugins_config = $config['mu_plugins'] ?? '';
		$mu_plugins_list   = ! empty( $mu_plugins_config ) ? array_map( 'trim', explode( ',', $mu_plugins_config ) ) : [];

		$is_mu_plugin = in_array( $repo_name, $mu_plugins_list, true )
		             || in_array( $slug, $mu_plugins_list, true )
		             || file_exists( $mu_plugin_dir . '/' . $slug )
		             || file_exists( $mu_plugin_dir . '/' . $slug . '.php' )
		             || file_exists( $mu_plugin_dir . '/_token_' . $slug . '.php' );

		$is_theme = ! $is_mu_plugin && (
		    file_exists( $theme_root . '/' . $slug . '/style.css' )
		    || ( strpos( $slug, 'theme' ) !== false )
		    || ( strpos( $slug, '-wp-' ) !== false && ! file_exists( WP_PLUGIN_DIR . '/' . $slug ) )
		);

		$base_dir_path   = $is_mu_plugin ? $mu_plugin_dir : ( $is_theme ? $theme_root : WP_PLUGIN_DIR );
		$target_dir_path = $base_dir_path . '/' . $slug;

		$plugin_file_path = $target_dir_path . '/' . $slug . '.php';
		$plugin_file      = $slug . '/' . $slug . '.php';
		$style_css_path   = $target_dir_path . '/style.css';

		// Extract old version before backup/update
		$old_version = 'not installed';
		if ( $is_mu_plugin ) {
			if ( file_exists( $target_dir_path ) && is_dir( $target_dir_path ) ) {
				$php_files = glob( $target_dir_path . '/*.php' );
				if ( is_array( $php_files ) ) {
					foreach ( $php_files as $file ) {
						$data = get_plugin_data( $file, false, false );
						if ( ! empty( $data['Version'] ) ) {
							$old_version = $data['Version'];
							break;
						}
					}
				}
			} elseif ( file_exists( $target_dir_path . '.php' ) ) {
				$data = get_plugin_data( $target_dir_path . '.php', false, false );
				if ( ! empty( $data['Version'] ) ) {
					$old_version = $data['Version'];
				}
			}
			$was_active = true;
		} elseif ( $is_theme ) {
			if ( function_exists( 'wp_get_theme' ) ) {
				$theme_obj = wp_get_theme( $slug );
				if ( $theme_obj->exists() ) {
					$old_version = $theme_obj->get( 'Version' ) ?: 'unknown';
				}
			}
			$was_active = function_exists( 'wp_get_theme' ) && wp_get_theme()->get_stylesheet() === $slug;
		} else {
			if ( file_exists( $plugin_file_path ) ) {
				$old_data    = get_plugin_data( $plugin_file_path, false, false );
				$old_version = ! empty( $old_data['Version'] ) ? $old_data['Version'] : 'unknown';
			}
			$was_active = is_plugin_active( $plugin_file );
		}

		// Step 3: Version Guard - skip a release that is already installed or older than what is installed
		$clean_old = ltrim( (string) $old_version, 'vV' );
		$clean_tag = ltrim( (string) $release_tag, 'vV' );
		$is_same_version = false;
		if ( $clean_old !== 'unknown' && $clean_old !== 'not installed' && ! empty( $clean_old ) && ! empty( $clean_tag ) ) {
			if ( $clean_old === $clean_tag ) {
				$is_same_version = true;
			} elseif ( function_exists( 'version_compare' ) && version_compare( $clean_old, $clean_tag, '==' ) ) {
				$is_same_version = true;
			}
		}

		if ( $is_same_version && ! $force_redeploy ) {
			return [
				'status'      => 'skipped',
				'step'        => 'version_check',
				'details'     => "Step skipped: '{$slug}' is already running version {$old_version} (Release {$release_tag}). Enable 'allow_redeploy' on the webhook to redeploy an identical version.",
				'slug'        => $slug,
				'old_version' => $old_version,
				'release_tag' => $release_tag,
			];
		}

		// Step 3b: a promoted or redelivered older release must not replace newer live code (2026-12-26:
		// 26.12.25 replaced Card Vault 26.12.26-29). A deliberate rollback goes through $force_redeploy.
		$isOlderRelease = Hookshot_Release_Version::is_older( (string) $release_tag, (string) $old_version );
		if ( $isOlderRelease && ! $force_redeploy ) {
			return [
				'status'      => 'skipped',
				'step'        => 'version_check',
				'details'     => "Step skipped: '{$slug}' release {$release_tag} is older than the installed version {$old_version}. To roll back on purpose, enable 'allow_redeploy' on the webhook or send a signed payload with 'force'.",
				'slug'        => $slug,
				'old_version' => $old_version,
				'release_tag' => $release_tag,
			];
		}

		// Clean up any stale backup directories from previous runs
		$stale_backups = glob( $base_dir_path . '/' . $slug . '_hookshot_backup_*' );
		if ( is_array( $stale_backups ) ) {
			foreach ( $stale_backups as $stale_dir ) {
				if ( $wp_filesystem->is_dir( $stale_dir ) ) {
					$wp_filesystem->delete( $stale_dir, true );
				}
			}
		}

		// Silent upgrader skin so it doesn't print HTML to the REST API request output
		if ( class_exists( 'Automatic_Upgrader_Skin' ) ) {
			$skin = new Automatic_Upgrader_Skin();
		} elseif ( class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
			$skin = new WP_Ajax_Upgrader_Skin();
		} else {
			$skin = new WP_Upgrader_Skin();
		}
		
		$upgrader = $is_theme ? new Theme_Upgrader( $skin ) : new Plugin_Upgrader( $skin );

		// Set up GitHub authentication ONLY for private repo downloads (stripping on S3 redirects)
		$auth_filter = function( $args, $url ) use ( $github_token, $is_private ) {
			$args['timeout'] = 900; // Allow 15-minute timeout for large ~80MB+ ZIP downloads
			if ( $is_private && ! empty( $github_token ) ) {
				if ( strpos( $url, 'api.github.com' ) !== false ) {
					$args['headers']['Authorization'] = 'token ' . $github_token;
					$args['headers']['Accept']        = 'application/octet-stream';
				} else {
					unset( $args['headers']['Authorization'] );
				}
			}
			return $args;
		};

		add_filter( 'http_request_args', $auth_filter, 10, 2 );

		// Add rename filter to normalize unzipped folder name to target slug
		$rename_filter = function( $source, $remote_source, $upgrader_obj, $hook_extra = null ) use ( $slug ) {
			global $wp_filesystem;
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			if ( ! is_object( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				$wp_filesystem = new WP_Filesystem_Direct( null );
			}
			$expected_dir = $slug;
			$source_dir   = untrailingslashit( $source );
			$source_base  = basename( $source_dir );
			
			if ( $source_base === $expected_dir ) {
				return $source;
			}
			
			$remote_dir = untrailingslashit( $remote_source );
			$new_source = $remote_dir . '/' . $expected_dir;

			if ( $wp_filesystem->is_dir( $new_source ) ) {
				$wp_filesystem->delete( $new_source, true );
			}
			if ( $wp_filesystem->move( $source, $new_source ) ) {
				return trailingslashit( $new_source );
			}
			if ( function_exists( 'copy_dir' ) ) {
				$copy_res = copy_dir( $source, $new_source );
				if ( ! is_wp_error( $copy_res ) && $copy_res !== false ) {
					$wp_filesystem->delete( $source, true );
					return trailingslashit( $new_source );
				}
			}
			return $source;
		};
		
		add_filter( 'upgrader_source_selection', $rename_filter, 10, 4 );

		// Pre-flight check: Download and verify release ZIP package BEFORE creating backups or touching plugin files
		$tmp_download = download_url( $download_url, 900 );
		if ( is_wp_error( $tmp_download ) ) {
			remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
			remove_filter( 'http_request_args', $auth_filter, 10 );
			return [
				'status'      => 'error',
				'details'     => 'Failed to download release package (HTTP 404 or network error): ' . $tmp_download->get_error_message(),
				'slug'        => $slug,
				'old_version' => $old_version,
				'target_tag'  => $release_tag,
			];
		}

		// Create backup of existing item
		$backup_dir_path = $base_dir_path . '/' . $slug . '_hookshot_backup_' . time();
		$backup_created  = false;
		
		if ( $wp_filesystem->is_dir( $target_dir_path ) ) {
			$res            = copy_dir( $target_dir_path, $backup_dir_path );
			$backup_created = ! is_wp_error( $res ) && $res !== false;
			
			if ( ! $backup_created ) {
				@unlink( $tmp_download );
				remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
				remove_filter( 'http_request_args', $auth_filter, 10 );
				return [
					'status'       => 'error',
					'details'      => 'Failed to create backup of existing package. Aborting update to prevent data loss.',
					'slug'         => $slug,
					'old_version'  => $old_version,
					'target_tag'   => $release_tag,
				];
			}
		}

		// Check if performing a self-update of Hookshot plugin itself
		$is_self_update = ! $is_theme && ! $is_mu_plugin && ( $slug === 'xophz-compass-hookshot' || strpos( __FILE__, '/' . $slug . '/' ) !== false );

		if ( $is_mu_plugin ) {
			$tmp_file = $tmp_download;

			$tmp_dir = WP_CONTENT_DIR . '/upgrade/hookshot_mu_' . time();
			$wp_filesystem->mkdir( $tmp_dir );

			$unzipped = unzip_file( $tmp_file, $tmp_dir );
			@unlink( $tmp_file );

			if ( is_wp_error( $unzipped ) || ! $unzipped ) {
				remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
				remove_filter( 'http_request_args', $auth_filter, 10 );
				$wp_filesystem->delete( $tmp_dir, true );
				if ( $backup_created ) {
					$wp_filesystem->delete( $backup_dir_path, true );
				}
				$err = is_wp_error( $unzipped ) ? $unzipped->get_error_message() : 'Failed to unzip mu-plugin package.';
				return [
					'status'       => 'error',
					'details'      => 'MU-Plugin extraction failed: ' . $err,
					'slug'         => $slug,
					'item_type'    => 'mu-plugin',
					'old_version'  => $old_version,
					'target_tag'   => $release_tag,
				];
			}

			// Find extracted source directory inside $tmp_dir
			$entries          = array_diff( scandir( $tmp_dir ), [ '.', '..' ] );
			$extracted_source = $tmp_dir;
			if ( count( $entries ) === 1 ) {
				$first = reset( $entries );
				if ( is_dir( $tmp_dir . '/' . $first ) ) {
					$extracted_source = $tmp_dir . '/' . $first;
				}
			}

			if ( ! $wp_filesystem->is_dir( $target_dir_path ) ) {
				$wp_filesystem->mkdir( $target_dir_path );
			}

			// Copy files cleanly over existing target directory
			$copied = copy_dir( $extracted_source, $target_dir_path );
			$wp_filesystem->delete( $tmp_dir, true );

			remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
			remove_filter( 'http_request_args', $auth_filter, 10 );

			if ( is_wp_error( $copied ) || $copied === false ) {
				// Rollback from backup if copy failed
				if ( $backup_created ) {
					copy_dir( $backup_dir_path, $target_dir_path );
					$wp_filesystem->delete( $backup_dir_path, true );
				}
				return [
					'status'             => 'error',
					'details'            => 'MU-Plugin copy_dir failed to overwrite plugin files.',
					'slug'               => $slug,
					'item_type'          => 'mu-plugin',
					'old_version'        => $old_version,
					'target_tag'         => $release_tag,
					'rollback_performed' => true,
				];
			}

			// Clean backup on success
			if ( $backup_created ) {
				$wp_filesystem->delete( $backup_dir_path, true );
			}

			// Invalidate OPcache for PHP files in mu-plugin directory
			if ( function_exists( 'opcache_invalidate' ) ) {
				$all_php = glob( $target_dir_path . '/*.php' );
				if ( is_array( $all_php ) ) {
					foreach ( $all_php as $php_file ) {
						@opcache_invalidate( $php_file, true );
					}
				}
				$token_file = $mu_plugin_dir . '/_token_' . $slug . '.php';
				if ( file_exists( $token_file ) ) {
					@opcache_invalidate( $token_file, true );
				}
			}

			// Handle Genesis Wave token regeneration
			$token_file = $mu_plugin_dir . '/_token_' . $slug . '.php';
			if ( file_exists( $token_file ) ) {
				@unlink( $token_file );
			}
			if ( function_exists( 'genesisWave' ) ) {
				@genesisWave( $mu_plugin_dir );
			}

			// Extract new version
			$new_version = 'unknown';
			$php_files   = glob( $target_dir_path . '/*.php' );
			if ( is_array( $php_files ) ) {
				foreach ( $php_files as $file ) {
					$data = get_plugin_data( $file, false, false );
					if ( ! empty( $data['Version'] ) ) {
						$new_version = $data['Version'];
						break;
					}
				}
			}
			if ( $new_version === 'unknown' ) {
				$new_version = $release_tag;
			}

			delete_site_transient( 'update_plugins' );
			delete_transient( 'xophz_gh_rel_' . md5( 'HalloftheGods/' . $slug ) );

			return [
				'status'        => 'success',
				'step'          => 'complete',
				'details'       => "MU-Plugin '{$slug}' updated successfully: v{$old_version} -> v{$new_version} (Release {$release_tag}).",
				'slug'          => $slug,
				'item_type'     => 'mu-plugin',
				'old_version'   => $old_version,
				'new_version'   => $new_version,
				'upgrade_path'  => "v{$old_version} -> v{$new_version}",
				'release_tag'   => $release_tag,
				'was_active'    => true,
				'is_active'     => true,
				'backups_clean' => true,
			];
		}

		if ( $is_self_update ) {
			$tmp_file = $tmp_download;

			$tmp_dir = WP_CONTENT_DIR . '/upgrade/hookshot_self_upd_' . time();
			$wp_filesystem->mkdir( $tmp_dir );

			$unzipped = unzip_file( $tmp_file, $tmp_dir );
			@unlink( $tmp_file );

			if ( is_wp_error( $unzipped ) || ! $unzipped ) {
				remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
				remove_filter( 'http_request_args', $auth_filter, 10 );
				$wp_filesystem->delete( $tmp_dir, true );
				if ( $backup_created ) {
					$wp_filesystem->delete( $backup_dir_path, true );
				}
				$err = is_wp_error( $unzipped ) ? $unzipped->get_error_message() : 'Failed to unzip self-update package.';
				return [
					'status'       => 'error',
					'details'      => 'Self-update extraction failed: ' . $err,
					'slug'         => $slug,
					'old_version'  => $old_version,
					'target_tag'   => $release_tag,
				];
			}

			// Find extracted source directory inside $tmp_dir
			$entries          = array_diff( scandir( $tmp_dir ), [ '.', '..' ] );
			$extracted_source = $tmp_dir;
			if ( count( $entries ) === 1 ) {
				$first = reset( $entries );
				if ( is_dir( $tmp_dir . '/' . $first ) ) {
					$extracted_source = $tmp_dir . '/' . $first;
				}
			}

			// Copy files cleanly over existing target directory WITHOUT deleting target directory
			$copied = copy_dir( $extracted_source, $target_dir_path );
			$wp_filesystem->delete( $tmp_dir, true );

			remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
			remove_filter( 'http_request_args', $auth_filter, 10 );

			if ( is_wp_error( $copied ) || $copied === false ) {
				// Rollback from backup if copy failed
				if ( $backup_created ) {
					copy_dir( $backup_dir_path, $target_dir_path );
					$wp_filesystem->delete( $backup_dir_path, true );
				}
				return [
					'status'             => 'error',
					'details'            => 'Self-update copy_dir failed to overwrite plugin files.',
					'slug'               => $slug,
					'old_version'        => $old_version,
					'target_tag'         => $release_tag,
					'rollback_performed' => true,
				];
			}

			// Clean backup on success
			if ( $backup_created ) {
				$wp_filesystem->delete( $backup_dir_path, true );
			}

			// Ensure active_plugins option retains self plugin file
			if ( $was_active ) {
				$active_plugins = (array) get_option( 'active_plugins', [] );
				if ( ! in_array( $plugin_file, $active_plugins, true ) ) {
					$active_plugins[] = $plugin_file;
					update_option( 'active_plugins', array_values( array_unique( $active_plugins ) ) );
				}
			}

			// Invalidate OPcache on self-update
			if ( function_exists( 'opcache_invalidate' ) && file_exists( $plugin_file_path ) ) {
				@opcache_invalidate( $plugin_file_path, true );
			}

			// Extract new version cleanly after OPcache invalidation
			$new_version = 'unknown';
			if ( file_exists( $plugin_file_path ) ) {
				$new_data    = get_plugin_data( $plugin_file_path, false, false );
				$new_version = ! empty( $new_data['Version'] ) ? $new_data['Version'] : $release_tag;
			}

			delete_site_transient( 'update_plugins' );
			delete_transient( 'xophz_gh_rel_' . md5( 'HalloftheGods/' . $slug ) );

			return [
				'status'         => 'success',
				'step'           => 'complete',
				'details'        => "Plugin '{$slug}' (self-update) updated successfully: v{$old_version} -> v{$new_version} (Release {$release_tag}).",
				'slug'           => $slug,
				'item_type'      => 'plugin',
				'old_version'    => $old_version,
				'new_version'    => $new_version,
				'upgrade_path'   => "v{$old_version} -> v{$new_version}",
				'release_tag'    => $release_tag,
				'was_active'     => $was_active,
				'is_active'      => is_plugin_active( $plugin_file ),
				'backups_clean'  => true,
			];
		}

		// Unpack and install into a staging directory under wp-content/hookshot, then swap it into place
		// with two renames. Deleting the live directory and letting the upgrader copy the new files in
		// one by one gave every deploy a window where the main file existed but its includes did not,
		// which is the fatal the 2026-10-26 skeleton froze in place.
		$installed = $this->install_staged( $upgrader, $tmp_download, $target_dir_path, $is_theme );
		@unlink( $tmp_download );
		
		remove_filter( 'upgrader_source_selection', $rename_filter, 10 );
		remove_filter( 'http_request_args', $auth_filter, 10 );

		// Invalidate OPcache so PHP loads newly written files from disk immediately
		if ( function_exists( 'opcache_invalidate' ) ) {
			if ( file_exists( $plugin_file_path ) ) {
				@opcache_invalidate( $plugin_file_path, true );
			}
			if ( $is_theme && file_exists( $style_css_path ) ) {
				@opcache_invalidate( $style_css_path, true );
			}
		}

		// Check entry point existence after extraction
		if ( $is_theme ) {
			$item_missing = ! $wp_filesystem->is_file( $style_css_path );
		} else {
			if ( ! $wp_filesystem->is_file( $plugin_file_path ) && $wp_filesystem->is_dir( $target_dir_path ) ) {
				$php_files = glob( $target_dir_path . '/*.php' );
				if ( is_array( $php_files ) ) {
					foreach ( $php_files as $file ) {
						$data = get_plugin_data( $file, false, false );
						if ( ! empty( $data['Name'] ) ) {
							$plugin_file_path = $file;
							$plugin_file      = $slug . '/' . basename( $file );
							break;
						}
					}
				}
			}
			$item_missing = ! $wp_filesystem->is_file( $plugin_file_path );
		}

		// Reactivation & error interception
		$activation_error = null;
		if ( ! is_wp_error( $installed ) && $installed && ! $item_missing && $was_active ) {
			if ( $is_theme && function_exists( 'switch_theme' ) ) {
				switch_theme( $slug );
			} elseif ( function_exists( 'activate_plugin' ) ) {
				$act_res = activate_plugin( $plugin_file );
				if ( is_wp_error( $act_res ) ) {
					$activation_error = $act_res->get_error_message();
				} else {
					$active_plugins = (array) get_option( 'active_plugins', [] );
					if ( ! in_array( $plugin_file, $active_plugins, true ) ) {
						$active_plugins[] = $plugin_file;
						update_option( 'active_plugins', array_values( array_unique( $active_plugins ) ) );
					}
				}
			}
		}

		$install_failed = is_wp_error( $installed ) || ! $installed || ! empty( $activation_error );

		// Self-healing Rollback Execution
		$rollback_performed = false;
		if ( $backup_created ) {
			if ( $install_failed || $item_missing ) {
				if ( $wp_filesystem->is_dir( $target_dir_path ) ) {
					$wp_filesystem->delete( $target_dir_path, true );
				}
				$wp_filesystem->move( $backup_dir_path, $target_dir_path );
				if ( $was_active && ! $is_theme && function_exists( 'activate_plugin' ) ) {
					@activate_plugin( $plugin_file );
				}
				$installed          = false;
				$item_missing       = false;
				$rollback_performed = true;

				$roll_reason = $activation_error ? "Activation failed: {$activation_error}" : 'Package extraction/installation failed.';
				Hookshot_Notifier::notify_failure( $webhook_id, "Self-healing rollback triggered for {$slug}: {$roll_reason}", 'GitHub Release Bridge' );
			} else {
				// Delete backup on verified clean installation
				$wp_filesystem->delete( $backup_dir_path, true );
			}
		}

		if ( ! is_wp_error( $installed ) && $installed && ! $item_missing ) {
			// Extract new version with refreshed OPcache
			$new_version = 'unknown';
			if ( $is_theme ) {
				if ( function_exists( 'wp_get_theme' ) ) {
					$theme_obj = wp_get_theme( $slug );
					if ( $theme_obj->exists() ) {
						$new_version = $theme_obj->get( 'Version' ) ?: $release_tag;
					}
				}
			} else {
				if ( file_exists( $plugin_file_path ) ) {
					$new_data    = get_plugin_data( $plugin_file_path, false, false );
					$new_version = ! empty( $new_data['Version'] ) ? $new_data['Version'] : $release_tag;
				}
			}
			
			// Clear update transients
			delete_site_transient( $is_theme ? 'update_themes' : 'update_plugins' );
			delete_transient( 'xophz_gh_rel_' . md5( 'HalloftheGods/' . $slug ) );

			$item_type = $is_theme ? 'Theme' : 'Plugin';

			return [
				'status'         => 'success',
				'step'           => 'complete',
				'details'        => "{$item_type} '{$slug}' updated successfully: v{$old_version} -> v{$new_version} (Release {$release_tag}).",
				'slug'           => $slug,
				'item_type'      => $is_theme ? 'theme' : 'plugin',
				'old_version'    => $old_version,
				'new_version'    => $new_version,
				'upgrade_path'   => "v{$old_version} -> v{$new_version}",
				'release_tag'    => $release_tag,
				'was_active'     => $was_active,
				'is_active'      => $is_theme ? ( wp_get_theme()->get_stylesheet() === $slug ) : is_plugin_active( $plugin_file ),
				'backups_clean'  => true,
			];
		}

		// Gather detailed diagnostic error message
		$diag_errors = [];
		if ( is_wp_error( $installed ) ) {
			$diag_errors[] = $installed->get_error_message();
		}
		if ( ! empty( $activation_error ) ) {
			$diag_errors[] = "Plugin activation error: {$activation_error}";
		}
		if ( is_object( $skin ) && method_exists( $skin, 'get_errors' ) ) {
			$skin_errors = $skin->get_errors();
			if ( is_wp_error( $skin_errors ) && $skin_errors->has_errors() ) {
				$diag_errors[] = implode( ' | ', $skin_errors->get_error_messages() );
			}
		}
		if ( is_object( $skin ) && method_exists( $skin, 'get_upgrade_messages' ) ) {
			$skin_msgs = $skin->get_upgrade_messages();
			if ( ! empty( $skin_msgs ) && is_array( $skin_msgs ) ) {
				$clean_msgs = array_filter( array_map( 'strip_tags', $skin_msgs ) );
				if ( ! empty( $clean_msgs ) ) {
					$diag_errors[] = implode( ' | ', $clean_msgs );
				}
			}
		}
		if ( $item_missing ) {
			$missing_target = $is_theme ? 'style.css' : $plugin_file;
			$diag_errors[]  = "Main " . ( $is_theme ? 'theme' : 'plugin' ) . " file missing at '{$missing_target}' after extraction.";
		}
		if ( empty( $diag_errors ) ) {
			$diag_errors[] = 'Package upgrade failed during ZIP installation.';
		}
		$err_msg = implode( ' ; ', array_unique( $diag_errors ) );

		return [
			'status'             => 'error',
			'step'               => 'installation_failed',
			'details'            => $err_msg,
			'slug'               => $slug,
			'item_type'          => $is_theme ? 'theme' : 'plugin',
			'old_version'        => $old_version,
			'target_tag'         => $release_tag,
			'rollback_performed' => $rollback_performed,
		];
	}

	/**
	 * Installs $package into a staging directory and swaps it into $target_dir_path with renames.
	 *
	 * Plugin_Upgrader::install() and Theme_Upgrader::install() copy straight into the live directory;
	 * this runs the same upgrader with a staging destination, so the live directory changes only by
	 * two renames (old aside, new in) and is never half-written. The retired copy and the stage are
	 * removed afterwards; on a failed swap the old directory is put back.
	 *
	 * @param WP_Upgrader $upgrader        Plugin_Upgrader or Theme_Upgrader with a silent skin.
	 * @param string      $package         Local path of the downloaded release zip.
	 * @param string      $target_dir_path Live directory, e.g. WP_PLUGIN_DIR/<slug>.
	 * @param bool        $is_theme        Theme install (style.css) rather than a plugin.
	 * @return true|WP_Error
	 */
	private function install_staged( $upgrader, $package, $target_dir_path, $is_theme ) {
		global $wp_filesystem;

		// Not under wp-content/upgrade: WP_Upgrader::unpack_package() empties that directory on every run.
		$slug       = basename( $target_dir_path );
		$stage_root = Hookshot_Install_Lock::work_dir() . '/stage-' . Hookshot_Install_Lock::safe_slug( $slug ) . '-' . time();
		$staged     = $stage_root . '/' . $slug;
		$retired    = $stage_root . '/retired';

		if ( $wp_filesystem->is_dir( $stage_root ) ) {
			$wp_filesystem->delete( $stage_root, true );
		}
		if ( ! $wp_filesystem->mkdir( $stage_root, FS_CHMOD_DIR ) ) {
			return new WP_Error( 'stage_failed', "Could not create the staging directory {$stage_root}." );
		}

		// What Plugin_Upgrader::install() / Theme_Upgrader::install() do, with our destination.
		$upgrader->init();
		$upgrader->install_strings();
		add_filter( 'upgrader_source_selection', [ $upgrader, 'check_package' ] );
		$result = $upgrader->run( [
			'package'           => $package,
			'destination'       => $staged,
			'clear_destination' => true,
			'clear_working'     => true,
			'hook_extra'        => [ 'type' => $is_theme ? 'theme' : 'plugin', 'action' => 'install' ],
		] );
		remove_filter( 'upgrader_source_selection', [ $upgrader, 'check_package' ] );

		if ( is_wp_error( $result ) || ! $result || ! $wp_filesystem->is_dir( $staged ) ) {
			$wp_filesystem->delete( $stage_root, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_Error( 'stage_failed', "The upgrader produced nothing at {$staged}." );
		}

		// The swap: the live directory is absent only between these two renames.
		if ( $wp_filesystem->is_dir( $target_dir_path ) && ! $wp_filesystem->move( $target_dir_path, $retired ) ) {
			$wp_filesystem->delete( $stage_root, true );
			return new WP_Error( 'swap_failed', "Could not move the current {$slug} aside." );
		}
		if ( ! $wp_filesystem->move( $staged, $target_dir_path ) ) {
			// A rename cannot cross filesystems; copy instead (the pre-fix behaviour, with its short window).
			$copied = $wp_filesystem->mkdir( $target_dir_path, FS_CHMOD_DIR ) ? copy_dir( $staged, $target_dir_path ) : false;
			if ( is_wp_error( $copied ) || ! $copied ) {
				$wp_filesystem->delete( $target_dir_path, true );
				if ( $wp_filesystem->is_dir( $retired ) ) {
					$wp_filesystem->move( $retired, $target_dir_path );
				}
				$wp_filesystem->delete( $stage_root, true );
				return new WP_Error( 'swap_failed', "Could not move or copy the staged {$slug} into place; the previous files were kept." );
			}
		}

		$wp_filesystem->delete( $stage_root, true );

		if ( $is_theme && function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( true );
		} elseif ( ! $is_theme && function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		return true;
	}

	public function bridge_github_sponsors( $payload, $webhook_id, $config ) {
		$action = self::extract_field( $payload, 'action' ) ?: 'created';
		$sponsor_login = self::extract_field( $payload, 'sponsorship.sponsor.login' );
		
		if ( empty( $sponsor_login ) ) {
			$sponsor_login = self::extract_field( $payload, 'sender.login' );
		}

		if ( empty( $sponsor_login ) ) {
			return [
				'status'  => 'skipped',
				'details' => 'No sponsor login found in payload.',
			];
		}

		$tier_name = self::extract_field( $payload, 'sponsorship.tier.name' ) ?: '$9 a month';
		$price_usd = (float) ( self::extract_field( $payload, 'sponsorship.tier.monthly_price_in_dollars' ) ?: 9 );

		$tier_slug = 'solo_sponsor';
		if ( $price_usd >= 49 || stripos( $tier_name, 'team' ) !== false || stripos( $tier_name, 'power puff' ) !== false ) {
			$tier_slug = 'team_power_puff';
		}

		$is_cancelled = $action === 'cancelled';

		if ( class_exists( 'Gatekeeper_Entitlements' ) ) {
			if ( $is_cancelled ) {
				Gatekeeper_Entitlements::cancel_sponsor( $sponsor_login );
				$gatekeeper_result = [ 'action' => 'cancelled', 'user' => $sponsor_login ];
			} else {
				$gatekeeper_result = Gatekeeper_Entitlements::record_sponsor( $sponsor_login, $tier_slug, [
					'tier_name'  => $tier_name,
					'price_usd'  => $price_usd,
					'webhook_id' => $webhook_id,
					'action'     => $action,
				] );
			}
		} else {
			$sponsors = get_option( 'compass_gatekeeper_sponsors', [] );
			if ( $is_cancelled ) {
				if ( isset( $sponsors[ $sponsor_login ] ) ) {
					$sponsors[ $sponsor_login ]['status'] = 'cancelled';
				}
			} else {
				$sponsors[ $sponsor_login ] = [
					'github_user' => $sponsor_login,
					'tier'        => $tier_slug,
					'status'      => 'active',
					'updated_at'  => current_time( 'mysql' ),
				];
			}
			update_option( 'compass_gatekeeper_sponsors', $sponsors, false );
			$gatekeeper_result = [ 'fallback_synced' => true ];
		}

		do_action( 'xophz_github_sponsorship_sync', [
			'action'      => $action,
			'github_user' => $sponsor_login,
			'tier'        => $tier_slug,
			'price_usd'   => $price_usd,
			'gatekeeper'  => $gatekeeper_result,
		] );

		return [
			'status'      => 'success',
			'action'      => $action,
			'github_user' => $sponsor_login,
			'tier'        => $tier_slug,
			'gatekeeper'  => $gatekeeper_result,
		];
	}

	private static function extract_field( $payload, $field_path ) {
		$isNested = strpos( $field_path, '.' ) !== false;
		if ( ! $isNested ) {
			return $payload[ $field_path ] ?? null;
		}

		$segments = explode( '.', $field_path );
		$current = $payload;

		foreach ( $segments as $segment ) {
			$isAccessible = is_array( $current ) && isset( $current[ $segment ] );
			if ( ! $isAccessible ) {
				return null;
			}
			$current = $current[ $segment ];
		}

		return $current;
	}
}
