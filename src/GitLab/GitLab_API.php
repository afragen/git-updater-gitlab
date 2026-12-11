<?php
/**
 * Git Updater - GitLab
 *
 * @author    Andy Fragen
 * @license   MIT
 * @link      https://github.com/afragen/git-updater-gitlab
 * @package   git-updater-gitlab
 */

namespace Fragen\Git_Updater\API;

use Fragen\Singleton;
use stdClass;

/*
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}


/**
 * Class GitLab_API
 *
 * Get remote data from a GitLab repo.
 *
 * @author  Andy Fragen
 */
class GitLab_API extends API implements API_Interface {
	/**
	 * GitLab project ID.
	 *
	 * @var string
	 */
	protected $id = '';

	/**
	 * Memoized release-asset probe results keyed by URL.
	 *
	 * @var array<string, string|false>
	 */
	private $release_asset_probe = [];

	/**
	 * Constructor.
	 *
	 * @param null|stdClass $type plugin|theme.
	 */
	public function __construct( $type = null ) {
		parent::__construct();
		$this->type = $type;
		$this->id   = null === $type
			? ''
			: rawurlencode( implode( '/', [ $type->owner ?? '', $type->slug ?? '' ] ) );
		$this->set_default_credentials();
		$this->settings_hook( $this );
		$this->add_settings_subtab();
		$this->add_install_fields( $this );
	}

	/**
	 * Set default credentials if option not set.
	 */
	protected function set_default_credentials() {
		$set_credentials = false;
		if ( ! isset( static::$options['gitlab_access_token'] ) ) {
			static::$options['gitlab_access_token'] = null;
			$set_credentials                        = true;
		}

		if ( $set_credentials ) {
			add_site_option( 'git_updater', static::$options );
		}
	}

	/**
	 * Read the remote file and parse headers.
	 *
	 * @param string $file Filename.
	 *
	 * @return bool
	 */
	public function get_remote_info( $file ) {
		return $this->get_remote_api_info( 'gitlab', "/projects/{$this->id}/repository/files/{$file}" );
	}

	/**
	 * Get remote info for tags.
	 *
	 * @return bool|null
	 */
	public function get_remote_tag() {
		return $this->get_remote_api_tag( 'gitlab', "/projects/{$this->id}/repository/tags" );
	}

	/**
	 * Read the remote CHANGES.md file.
	 *
	 * @param null $changes The changelog filename - deprecated.
	 *
	 * @return bool|null
	 */
	public function get_remote_changes( $changes ) {
		return $this->get_remote_api_changes( 'gitlab', $changes, "/projects/{$this->id}/repository/files/:changelog" );
	}

	/**
	 * Read and parse remote readme.txt.
	 *
	 * @return bool|null
	 */
	public function get_remote_readme() {
		return $this->get_remote_api_readme( 'gitlab', "/projects/{$this->id}/repository/files/:readme" );
	}

	/**
	 * Read the repository meta from API.
	 *
	 * @return bool
	 */
	public function get_repo_meta() {
		$cache    = $this->get_repo_cache( $this->type->slug ?? false, false, [ 'meta' ] ) ?: [];
		$response = $cache['meta'] ?? false;

		if ( ! $response ) {
			self::$method = 'meta';
			$response     = $this->api( '/projects/' . $this->id );

			if ( $response ) {
				$response = $this->parse_meta_response( $response );
				$this->set_repo_cache( 'meta', $response );
			}
		}

		if ( $this->validate_response( $response ) || is_string( $response ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Create array of branches and download links as array.
	 *
	 * @return bool|null
	 */
	public function get_remote_branches() {
		return $this->get_remote_api_branches( 'gitlab', "/projects/{$this->id}/repository/branches" );
	}

	/**
	 * Get GitLab CI job artifacts download link.
	 *
	 * @param string|null $tag Tag/ref to check. Defaults to the newest tag.
	 *
	 * @return string|false Artifact URL when it exists, false otherwise.
	 */
	public function get_release_asset( $tag = null ) {
		$tag = $tag
			?? $this->type->newest_tag
			?? $this->get_newest_tag_from_cache( $this->type->slug ?? '' );

		if ( empty( $this->type->ci_job ) ) {
			return false;
		}

		$endpoint = $this->get_api_url( "/projects/{$this->id}/jobs/artifacts/{$tag}/download" );
		$endpoint = add_query_arg( [ 'job' => $this->type->ci_job ], $endpoint );

		if ( array_key_exists( $endpoint, $this->release_asset_probe ) ) {
			return $this->release_asset_probe[ $endpoint ];
		}

		$exists = $this->release_asset_exists( $endpoint );

		if ( $exists ) {
			$this->set_repo_cache( 'release_asset', $endpoint );
			$this->set_repo_cache( 'release_asset_download', $endpoint );
			$this->clear_release_asset_cache( [ 'release_asset_redirect' ] );
			$this->release_asset_probe[ $endpoint ] = $endpoint;

			return $endpoint;
		}

		// Drop a stale/dead cached URL so REST falls back to the archive link.
		$this->clear_release_asset_cache( [ 'release_asset', 'release_asset_download', 'release_asset_redirect' ] );
		$this->release_asset_probe[ $endpoint ] = false;

		return false;
	}

	/**
	 * Clear cached release-asset columns for this repo.
	 *
	 * Git Updater develop ships the DB cache table (`Repo_Cache_Table`);
	 * earlier versions (e.g. master) cache in site options and have no
	 * table class, so fall back to writing empty values through the cache
	 * API. Both paths normalize to an empty value, which REST treats as
	 * "no release asset".
	 *
	 * @param string[] $columns Cache columns to clear.
	 *
	 * @return void
	 */
	private function clear_release_asset_cache( array $columns ) {
		$slug = $this->type->slug ?? '';

		if ( ! class_exists( '\Fragen\Git_Updater\DB\Repo_Cache_Table' ) ) {
			foreach ( $columns as $column ) {
				$this->set_repo_cache( $column, '' );
			}

			return;
		}

		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$cache = $this->get_repo_cache( $slug, false, $columns ) ?: [];

		foreach ( array_intersect( array_keys( (array) $cache ), $columns ) as $column ) {
			$table->delete_entry( $slug, $column );
		}
	}

	/**
	 * Check whether a CI job artifact exists without downloading it.
	 *
	 * @param string $url Artifact download URL.
	 *
	 * @return bool
	 */
	private function release_asset_exists( string $url ): bool {
		$args = array_merge(
			$this->default_http_get_args,
			$this->add_auth_header( [], $url ),
			[
				'redirection'         => 0,
				'limit_response_size' => 1024,
			]
		);

		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return false;
		}

		return in_array( (int) wp_remote_retrieve_response_code( $response ), [ 200, 302, 303 ], true );
	}

	/**
	 * Get GitLab release assets.
	 *
	 * @return array
	 */
	public function get_release_assets() {
		return $this->get_api_release_assets( 'gitlab', "/projects/{$this->id}/releases" );
	}

	/**
	 * Return list of repository assets.
	 *
	 * @return bool|null
	 */
	public function get_repo_assets() {
		return $this->get_remote_api_assets( 'gitlab', "/projects/{$this->id}/repository/tree/?path=:path" );
	}

	/**
	 * Return list of files at repo root.
	 *
	 * @return bool|null
	 */
	public function get_repo_contents() {
		return $this->get_remote_api_contents( 'gitlab', "/projects/{$this->id}/repository/tree" );
	}
	/**
	 * Construct $this->type->download_link using GitLab API v4.
	 *
	 * @param boolean $branch_switch for direct branch changing.
	 *
	 * @return string $endpoint
	 */
	public function construct_download_link( $branch_switch = false ) {
		self::$method       = 'download_link';
		$download_link_base = $this->get_api_url( "/projects/{$this->id}/repository/archive.zip" );
		$download_link_base = remove_query_arg( 'private_token', $download_link_base );
		$endpoint           = '';

		/*
		 * Read tag data from the repo cache so non-fetch callers (rollback,
		 * branch switch, REST update, branch listings) resolve the correct
		 * endpoint even when $this->type has not been hydrated by a fetch.
		 */
		$cache      = $this->get_repo_cache( $this->type->slug ?? '', false, [ 'tags', 'newest_tag' ] ) ?: [];
		$tags       = $this->type->tags ?? [];
		$newest_tag = $this->type->newest_tag ?? '0.0.0';
		if ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			$tags = $cache['tags'];
		}
		if ( ! empty( $cache['newest_tag'] ) ) {
			$newest_tag = (string) $cache['newest_tag'];
		} elseif ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			// Missing newest_tag entry: derive newest from the cached tag list
			// (a flat list of names; sort_tags() semantics).
			$sorted = $cache['tags'];
			usort( $sorted, fn ( $a, $b ) => version_compare( trim( $b, 'v' ), trim( $a, 'v' ) ) );
			$newest_tag = (string) reset( $sorted );
		}

		$target   = false !== $branch_switch ? $branch_switch : $this->type->branch;
		$endpoint = add_query_arg( 'sha', $target, $endpoint );

		$tag = $this->is_tag_target( (string) $target ) ? $target : $newest_tag;

		// Release asset: use the CI job artifact only when it actually exists.
		// GitLab will use the release asset URL for both updating and installing.
		if ( $this->use_release_asset( $branch_switch ) ) {
			$release_asset = $this->get_release_asset( $tag );
			if ( $release_asset ) {
				return $release_asset;
			}
		}

		// If branch is primary branch (default) and tags are used, use newest tag.
		if ( $this->type->primary_branch === $target && ! empty( $tags ) ) {
			$endpoint = add_query_arg( 'sha', $newest_tag, $endpoint );
		}

		$download_link = $download_link_base . $endpoint;

		/**
		 * Filter download link so developers can point to specific ZipFile
		 * to use as a download link during a branch switch.
		 *
		 * @since 8.8.0
		 * @since 10.0.0
		 *
		 * @param string    $download_link Download URL.
		 * @param /stdClass $this->type    Repository object.
		 * @param string    $branch_switch Branch or tag for rollback or branch switching.
		 */
		return apply_filters( 'gu_post_construct_download_link', $download_link, $this->type, $branch_switch );
	}

	/**
	 * Check whether a string target is a tag (not a branch).
	 *
	 * @param string $target Target branch or tag.
	 *
	 * @return bool
	 */
	private function is_tag_target( string $target ): bool {
		return ! array_key_exists( $target, (array) ( $this->type->branches ?? [] ) );
	}

	/**
	 * Create GitLab API endpoints.
	 *
	 * @param GitLab_API|API $git      Git host specific API object.
	 * @param string         $endpoint Endpoint.
	 *
	 * @return string $endpoint
	 */
	public function add_endpoints( $git, $endpoint ) {
		switch ( $git::$method ) {
			case 'projects':
				$endpoint = add_query_arg( 'per_page', '100', $endpoint );
				break;
			case 'meta':
			case 'tags':
			case 'branches':
			case 'download_link':
				break;
			case 'file':
			case 'assets':
			case 'changes':
			case 'readme':
				$endpoint = add_query_arg( 'ref', $git->type->branch, $endpoint );
				break;
			case 'translation':
				$endpoint = add_query_arg( 'ref', $git->type->primary_branch, $endpoint );
				break;
			case 'release_asset':
				$endpoint = add_query_arg( 'job', $git->type->ci_job, $endpoint );
				break;
			default:
				break;
		}

		/*
		 * If GitLab CE/Enterprise return this endpoint.
		 */
		if ( ! empty( $git->type->enterprise_api ) ) {
			return $git->type->enterprise_api . $endpoint;
		}

		return $endpoint;
	}

	/**
	 * Parse API response call and return only array of tag numbers.
	 *
	 * @param stdClass|array $response Response from API call for tags.
	 *
	 * @return stdClass|array Array of tag numbers, object is error.
	 */
	public function parse_tag_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}

		$arr = [];
		array_map(
			function ( $e ) use ( &$arr ) {
				$arr[] = $e->name;

				return $arr;
			},
			(array) $response
		);

		return $arr;
	}

	/**
	 * Parse API response and return array of meta variables.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return array $arr Array of meta variables.
	 */
	public function parse_meta_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}
		$arr      = [];
		$response = [ $response ];

		array_filter(
			$response,
			function ( $e ) use ( &$arr ) {
				if ( isset( $e->visibility ) ) {
					$arr['private'] = 'private' === $e->visibility;
				} elseif ( isset( $e->public ) ) {
					$arr['private'] = ! $e->public;
				} else {
					$arr['private'] = null;
				}
				$arr['last_updated'] = $e->last_activity_at ?? '';
				$arr['added']        = $e->created_at ?? '';
				$arr['watchers']     = 0;
				$arr['forks']        = $e->forks_count ?? 0;
				$arr['open_issues']  = $e->open_issues_count ?? 0;
			}
		);

		return $arr;
	}

	/**
	 * Parse API response and return array with changelog in base64.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return array|stdClass $arr Array of changes in base64, object if error.
	 */
	public function parse_changelog_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}

		$arr      = [];
		$response = [ $response ];

		array_filter(
			$response,
			function ( $e ) use ( &$arr ) {
				$arr['changes'] = $e->content;
			}
		);

		return $arr;
	}

	/**
	 * Parse API response and return array of branch data.
	 *
	 * @param stdClass $response API response.
	 *
	 * @return array Array of branch data.
	 */
	public function parse_branch_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}

		/*
		 * Seed type->branches before the loop so construct_download_link()
		 * classifies branches versus tags during the per-branch download link
		 * resolution. populate_api_data() fills the repo object later; without
		 * this, every branch target is treated as a tag and release-asset repos
		 * re-resolve /releases for each branch.
		 */
		$this->type->branches = [];
		foreach ( $response as $branch ) {
			$this->type->branches[ $branch->name ] = [];
		}

		$branches = [];
		foreach ( $response as $branch ) {
			$branches[ $branch->name ]['download']         = $this->construct_download_link( $branch->name );
			$branches[ $branch->name ]['commit_hash']      = $branch->commit->id;
			$branches[ $branch->name ]['commit_timestamp'] = $branch->commit->committed_date;
		}

		return $branches;
	}

	/**
	 * Parse tags and create download links.
	 *
	 * @param stdClass|array $response  Response from API call.
	 * @param array          $repo_type Array of repo data.
	 *
	 * @return array
	 */
	protected function parse_tags( $response, $repo_type ) {
		$tags          = [];
		$download_link = "/projects/{$this->id}/repository/archive.zip";
		$download_link = $this->get_api_url( $download_link );

		foreach ( (array) $response as $tag ) {
			// Ignore leading 'v' and skip anything with dash or words.
			if ( ! preg_match( '/[^v]+[-a-z]+/', $tag ) ) {
				$tags[ $tag ] = add_query_arg( 'sha', $tag, $download_link );
			}
		}
		uksort( $tags, fn ( $a, $b ) => version_compare( ltrim( $b, 'v' ), ltrim( $a, 'v' ) ) );

		return $tags;
	}

	/**
	 * Parse remote root files/dirs.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return array{files: list<string>, dirs: list<string>}
	 */
	protected function parse_contents_response( $response ) {
		$files = [];
		$dirs  = [];

		foreach ( $response as $content ) {
			$content = (object) $content;
			if ( property_exists( $content, 'type' ) && 'blob' === $content->type ) {
				$files[] = $content->name;
			}
			if ( property_exists( $content, 'type' ) && 'tree' === $content->type ) {
				$dirs[] = $content->name;
			}
		}

		return [
			'files' => $files,
			'dirs'  => $dirs,
		];
	}

	/**
	 * Parse remote assets directory.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return stdClass|array
	 */
	protected function parse_asset_dir_response( $response ) {
		$assets = [];

		if ( isset( $response->message ) || is_wp_error( $response ) ) {
			return $response;
		}

		foreach ( $response as $asset ) {
			$assets[ $asset->name ] = $asset->download_url;
		}

		if ( empty( $assets ) ) {
			$assets['message'] = 'No assets found';
			$assets            = (object) $assets;
		}

		return $assets;
	}

	/**
	 * Add settings for GitLab.com, GitLab Community Edition.
	 * or GitLab Enterprise Access Token.
	 *
	 * @param array $auth_required Array of authentication data.
	 *
	 * @return void
	 */
	public function add_settings( $auth_required ) {
		if ( $auth_required['gitlab'] || $auth_required['gitlab_enterprise'] ) {
			add_settings_section(
				'gitlab_settings',
				esc_html__( 'GitLab Token', 'git-updater-gitlab' ),
				[ $this, 'print_section_gitlab_token' ],
				'git_updater_gitlab_install_settings'
			);
		}

		if ( $auth_required['gitlab_private'] || $auth_required['gitlab_enterprise'] ) {
			add_settings_section(
				'gitlab_id',
				esc_html__( 'GitLab Private Settings', 'git-updater-gitlab' ),
				[ $this, 'print_section_gitlab_info' ],
				'git_updater_gitlab_install_settings'
			);
		}

		$token_args = [
			'id'    => 'gitlab_access_token',
			'token' => true,
			'class' => $auth_required['gitlab'] ? '' : 'hidden',
		];
		$oauth_args = [
			'provider' => 'gitlab',
			'class'    => '',
		];

		if ( class_exists( 'Fragen\Git_Updater\OAuth\OAuth_Connect' ) ) {
			$oauth = Singleton::get_instance( 'OAuth\OAuth_Connect', $this );
			if ( $oauth->is_oauth_token( 'gitlab' ) ) {
				$token_args['class'] = trim( $token_args['class'] . ' hidden' );
			}
			if ( ! empty( static::$options['gitlab_access_token'] ) && ! $oauth->is_oauth_token( 'gitlab' ) ) {
				$oauth_args['class'] = trim( $oauth_args['class'] . ' hidden' );
			}

			$remove_args = [
				'provider' => 'gitlab',
				'class'    => '',
			];
			if ( empty( static::$options['gitlab_access_token'] ) || $oauth->is_oauth_token( 'gitlab' ) ) {
				$remove_args['class'] = trim( $remove_args['class'] . ' hidden' );
			}

			add_settings_field(
				'gitlab_oauth_connect',
				esc_html__( 'GitLab OAuth', 'git-updater-gitlab' ),
				[ $oauth, 'render_connect_field' ],
				'git_updater_gitlab_install_settings',
				'gitlab_settings',
				$oauth_args
			);

			add_settings_field(
				'gitlab_remove_token',
				esc_html__( 'Remove Token', 'git-updater-gitlab' ),
				[ $oauth, 'render_remove_token_field' ],
				'git_updater_gitlab_install_settings',
				'gitlab_settings',
				$remove_args
			);
		}

		add_settings_field(
			'gitlab_access_token',
			esc_html__( 'GitLab Access Token', 'git-updater-gitlab' ),
			[ Singleton::get_instance( 'Settings', $this ), 'token_callback_text' ],
			'git_updater_gitlab_install_settings',
			'gitlab_settings',
			$token_args
		);
	}

	/**
	 * Add values for individual repo add_setting_field().
	 *
	 * @return mixed
	 */
	public function add_repo_setting_field() {
		$setting_field['page']            = 'git_updater_gitlab_install_settings';
		$setting_field['section']         = 'gitlab_id';
		$setting_field['callback_method'] = [
			Singleton::get_instance( 'Settings', $this ),
			'token_callback_text',
		];

		return $setting_field;
	}

	/**
	 * Add subtab to Settings page.
	 */
	private function add_settings_subtab() {
		add_filter(
			'gu_add_settings_subtabs',
			function ( $subtabs ) {
				return array_merge( $subtabs, [ 'gitlab' => esc_html__( 'GitLab', 'git-updater-gitlab' ) ] );
			}
		);
	}

	/**
	 * Print the GitLab Settings text.
	 */
	public function print_section_gitlab_info() {
		esc_html_e( 'Enter your repository specific GitLab Access Token.', 'git-updater-gitlab' );
	}

	/**
	 * Print the GitLab Access Token Settings text.
	 */
	public function print_section_gitlab_token() {
		esc_html_e( 'Click the "Connect GitLab" button for an OAuth connection or enter your GitLab Access Token.', 'git-updater-gitlab' );
		printf( '<p class="description">%s</p>', esc_html__( 'Access tokens are stored in this site\'s options table. Database backups contain them in cleartext — handle backup files accordingly.', 'git-updater-gitlab' ) );
		$icon = plugin_dir_url( dirname( __DIR__ ) ) . 'assets/gitlab-logo.svg';
		printf( '<img class="git-oauth-icon" src="%s" alt="GitLab logo" />', esc_attr( $icon ) );
	}

	/**
	 * Add remote install settings fields.
	 *
	 * @param string $type Plugin|theme.
	 */
	public function add_install_settings_fields( $type ) {
		add_settings_field(
			'gitlab_access_token',
			esc_html__( 'GitLab Access Token', 'git-updater-gitlab' ),
			[ $this, 'gitlab_access_token' ],
			'git_updater_install_' . $type,
			$type
		);
	}

	/**
	 * GitLab Access Token for remote install.
	 */
	public function gitlab_access_token() {
		?>
		<label for="gitlab_access_token">
			<input class="gitlab_setting" type="password" style="width:50%;" id="gitlab_access_token" name="gitlab_access_token" value="" autocomplete="new-password">
			<br>
			<span class="description">
				<?php esc_html_e( 'Enter GitLab Access Token for private GitLab repositories.', 'git-updater-gitlab' ); ?>
			</span>
		</label>
		<?php
	}

	/**
	 * Add remote install feature, create endpoint.
	 *
	 * @param array $headers Array of headers.
	 * @param array $install Array of install data.
	 *
	 * @return mixed $install
	 */
	public function remote_install( $headers, $install ) {
		$gitlab_com                     = true;
		$options['gitlab_access_token'] = isset( static::$options['gitlab_access_token'] ) ? static::$options['gitlab_access_token'] : null;

		if ( 'gitlab.com' === $headers['host'] || empty( $headers['host'] ) ) {
			$base            = 'https://gitlab.com';
			$headers['host'] = 'gitlab.com';
		} else {
			$base       = $headers['base_uri'];
			$gitlab_com = false;
		}

		$project_id               = rawurlencode( $install['git_updater_repo'] );
		$install['download_link'] = "{$base}/api/v4/projects/{$project_id}/repository/archive.zip";
		$install['download_link'] = add_query_arg( 'sha', $install['git_updater_branch'], $install['download_link'] );

		/*
		 * Add/Save access token if present.
		 */
		if ( ! empty( $install['gitlab_access_token'] ) ) {
			$install['options'][ (string) $install['repo'] ] = $install['gitlab_access_token'];
		}

		return $install;
	}
}
