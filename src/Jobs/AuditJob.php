<?php
/**
 * Weekly audit.
 *
 * @package Anchormender
 */

namespace Anchormender\Jobs;

use Anchormender\Db\BulkJobRepository;
use Anchormender\Services\LinkAudit;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the link audit weekly and prunes old bulk jobs.
 */
class AuditJob {

	const HOOK = 'anchormender_audit_weekly';

	/**
	 * Audit.
	 *
	 * @var LinkAudit
	 */
	private $audit;

	/**
	 * Jobs.
	 *
	 * @var BulkJobRepository
	 */
	private $jobs;

	/**
	 * Constructor.
	 *
	 * @param LinkAudit         $audit Audit.
	 * @param BulkJobRepository $jobs Jobs.
	 */
	public function __construct( LinkAudit $audit, BulkJobRepository $jobs ) {
		$this->audit = $audit;
		$this->jobs  = $jobs;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function () {
				$this->run();
			}
		);
	}

	/**
	 * Run.
	 */
	public function run(): array {
		$this->jobs->prune( 30 );
		$result = $this->audit->run();
		update_option( 'anchormender_audit_last', time(), false );
		return $result;
	}

	/**
	 * Schedule.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK );
		}
	}

	/**
	 * Unschedule.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
