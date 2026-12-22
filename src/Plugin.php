<?php
/**
 * Plugin container.
 *
 * @package Anchormender
 */

namespace Anchormender;

defined( 'ABSPATH' ) || exit;

use Anchormender\Admin\Assets;
use Anchormender\Admin\Menu;
use Anchormender\Admin\Notices;
use Anchormender\Admin\PrivacyPolicy;
use Anchormender\Ai\Client as AiClient;
use Anchormender\Cli\Commands;
use Anchormender\Db\BulkJobRepository;
use Anchormender\Db\DocRepository;
use Anchormender\Db\KeywordRepository;
use Anchormender\Db\LinkRepository;
use Anchormender\Db\Schema;
use Anchormender\Db\SkipRepository;
use Anchormender\Editor\MetaBox;
use Anchormender\Jobs\AuditJob;
use Anchormender\Jobs\BulkApplyJob;
use Anchormender\Jobs\IndexManager;
use Anchormender\Jobs\Queue;
use Anchormender\Rest\BulkController;
use Anchormender\Rest\IndexController;
use Anchormender\Rest\ReportController;
use Anchormender\Rest\SettingsController;
use Anchormender\Rest\SuggestController;
use Anchormender\Services\Indexer;
use Anchormender\Services\Inserter;
use Anchormender\Services\KeywordMatcher;
use Anchormender\Services\LinkAudit;
use Anchormender\Services\LinkGraph;
use Anchormender\Services\LinkResolver;
use Anchormender\Services\SentenceMatcher;
use Anchormender\Services\Settings;
use Anchormender\Services\Suggester;
use Anchormender\Services\Tokenizer;

/**
 * Wires services together. Singleton.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Services keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private $services = array();

	/**
	 * Get or create the instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Get a service, creating it lazily.
	 *
	 * @param string $class_name Class name.
	 * @return object
	 */
	public function get( string $class_name ) {
		if ( ! isset( $this->services[ $class_name ] ) ) {
			$this->services[ $class_name ] = $this->make( $class_name );
		}
		return $this->services[ $class_name ];
	}

	/**
	 * Replace a service (tests).
	 *
	 * @param string $class_name Class name.
	 * @param object $service Instance.
	 */
	public function set( string $class_name, $service ): void {
		$this->services[ $class_name ] = $service;
	}

	/**
	 * Build a service with dependencies.
	 *
	 * @param string $class_name Class name.
	 * @return object
	 */
	private function make( string $class_name ) {
		switch ( $class_name ) {
			case Tokenizer::class:
				$extra = preg_split( '/[\s,]+/', (string) $this->get( Settings::class )->get( 'extra_stopwords', '' ), -1, PREG_SPLIT_NO_EMPTY );
				return new Tokenizer( (array) $extra );
			case Indexer::class:
				return new Indexer( $this->get( DocRepository::class ), $this->get( LinkRepository::class ), $this->get( Tokenizer::class ), $this->get( Settings::class ), $this->get( LinkResolver::class ), $this->get( KeywordRepository::class ) );
			case Suggester::class:
				return new Suggester( $this->get( DocRepository::class ), $this->get( LinkRepository::class ), $this->get( SkipRepository::class ), $this->get( Indexer::class ), $this->get( Settings::class ), $this->get( KeywordMatcher::class ), $this->get( KeywordRepository::class ) );
			case SentenceMatcher::class:
				return new SentenceMatcher( $this->get( Tokenizer::class ), $this->get( Settings::class ) );
			case KeywordMatcher::class:
				return new KeywordMatcher( $this->get( KeywordRepository::class ), $this->get( SentenceMatcher::class ), $this->get( Settings::class ) );
			case Inserter::class:
				return new Inserter( $this->get( LinkRepository::class ) );
			case LinkGraph::class:
				return new LinkGraph( $this->get( LinkRepository::class ), $this->get( Indexer::class ) );
			case LinkAudit::class:
				return new LinkAudit( $this->get( LinkRepository::class ), $this->get( LinkGraph::class ) );
			case AiClient::class:
				return new AiClient( $this->get( Settings::class ) );
			case IndexManager::class:
				return new IndexManager( $this->get( Indexer::class ), $this->get( DocRepository::class ), $this->get( Settings::class ) );
			case BulkApplyJob::class:
				return new BulkApplyJob( $this->get( BulkJobRepository::class ), $this->get( Inserter::class ), $this->get( Settings::class ) );
			case AuditJob::class:
				return new AuditJob( $this->get( LinkAudit::class ), $this->get( BulkJobRepository::class ) );
			case SuggestController::class:
				return new SuggestController( $this->get( Suggester::class ), $this->get( SentenceMatcher::class ), $this->get( Inserter::class ), $this->get( SkipRepository::class ), $this->get( DocRepository::class ), $this->get( AiClient::class ), $this->get( Settings::class ) );
			case ReportController::class:
				return new ReportController( $this->get( LinkGraph::class ), $this->get( LinkAudit::class ), $this->get( Suggester::class ), $this->get( SentenceMatcher::class ), $this->get( DocRepository::class ) );
			case BulkController::class:
				return new BulkController( $this->get( Suggester::class ), $this->get( SentenceMatcher::class ), $this->get( BulkApplyJob::class ), $this->get( BulkJobRepository::class ), $this->get( LinkRepository::class ) );
			case IndexController::class:
				return new IndexController( $this->get( IndexManager::class ) );
			case SettingsController::class:
				return new SettingsController( $this->get( Settings::class ) );
			case Assets::class:
				return new Assets( $this->get( Settings::class ) );
			case Notices::class:
				return new Notices( $this->get( DocRepository::class ) );
			case MetaBox::class:
				return new MetaBox( $this->get( Settings::class ) );
			case Commands::class:
				return new Commands( $this );
			default:
				return new $class_name();
		}
	}

	/**
	 * Register hooks.
	 */
	private function boot(): void {
		Schema::maybe_upgrade();

		$this->get( IndexManager::class )->register_hooks();
		$this->get( BulkApplyJob::class )->register_hooks();
		$this->get( AuditJob::class )->register_hooks();

		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_saved' ) );

		if ( is_admin() ) {
			$this->get( Menu::class )->register_hooks();
			$this->get( Assets::class )->register_hooks();
			$this->get( Notices::class )->register_hooks();
			$this->get( PrivacyPolicy::class )->register_hooks();
			$this->get( MetaBox::class )->register_hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->get( Commands::class )->register();
		}
	}

	/**
	 * Register REST controllers.
	 */
	public function register_rest(): void {
		foreach ( array( SuggestController::class, ReportController::class, BulkController::class, IndexController::class, SettingsController::class ) as $controller ) {
			$this->get( $controller )->register_routes();
		}
	}

	/**
	 * Settings saved: rebuild tokenizer-dependent services.
	 */
	public function on_settings_saved(): void {
		unset( $this->services[ Tokenizer::class ], $this->services[ Indexer::class ], $this->services[ Suggester::class ], $this->services[ SentenceMatcher::class ], $this->services[ Inserter::class ], $this->services[ LinkGraph::class ], $this->services[ LinkAudit::class ], $this->services[ KeywordMatcher::class ] );
	}

	/**
	 * Activation.
	 */
	public static function activate(): void {
		Schema::install();
		Settings::ensure_defaults();
		AuditJob::schedule();
		update_option( 'anchormender_activated_at', time(), false );
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate(): void {
		AuditJob::unschedule();
		foreach ( array( IndexManager::HOOK_BATCH, IndexManager::HOOK_SINGLE, BulkApplyJob::HOOK ) as $hook ) {
			Queue::cancel( $hook );
		}
		// An index build cannot survive deactivation; a stale "running" state would block the next one.
		delete_option( 'anchormender_index_state' );
		delete_option( IndexManager::LOCK );
	}
}
