<?php

/**
 * Keepiq ExpireSharesJob
 *
 * Every fifteen minutes: warn holders whose access ends within a day, and
 * remove access whose end date passed (sharing-use-only-and-expiring-shares
 * D5). Reads already stop serving an expired copy at its end date; this job
 * only cleans up and notifies.
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\BackgroundJob;

use DateInterval;
use DateTime;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\ShareExpiryServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The share expiry sweep.
 */
class ExpireSharesJob extends TimedJob {

	/**
	 * App config key holding the end of the last warning window, so each
	 * holder is warned once however often the job runs.
	 *
	 * @var string
	 */
	public const WARNED_UNTIL_KEY = 'share_access_warned_until';

	/**
	 * Constructor for ExpireSharesJob.
	 *
	 * @param ITimeFactory       $time      The time factory
	 * @param ShareExpiryServiceInterface $expiry    The expiry service
	 * @param IAppConfig         $appConfig The app config (warning window)
	 * @param LoggerInterface    $logger    The logger
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private ShareExpiryServiceInterface $expiry,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 900);
	}//end __construct()

	/**
	 * Warn, then expire. Fail-soft: a failed warning never blocks expiry.
	 *
	 * @param mixed $argument Unused job argument
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Mandated by TimedJob::run().
	 *
	 * @spec openspec/specs/expiring-shares/spec.md#requirement-a-background-job-removes-expired-access
	 */
	protected function run($argument): void {
		$now = new DateTime();
		$this->warn(now: $now);

		try {
			$this->logEnded(ended: $this->expiry->expire(now: $now));
		} catch (Throwable $exception) {
			$this->logger->error(
				'Keepiq: share expiry failed: ' . $exception->getMessage(),
				['exception' => $exception, 'app' => 'keepiq']
			);
		}
	}//end run()

	/**
	 * Log how many shared secrets lost access, when any did.
	 *
	 * @param int $ended The number ended.
	 *
	 * @return void
	 */
	private function logEnded(int $ended): void {
		if ($ended > 0) {
			$this->logger->info('Keepiq: ended access to ' . $ended . ' shared secret(s)', ['app' => 'keepiq']);
		}
	}//end logEnded()

	/**
	 * Warn the holders whose access ends between the end of the previous
	 * window and a day from now.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return void
	 *
	 * @spec openspec/specs/expiring-shares/spec.md#requirement-people-are-told-before-and-when-access-ends
	 */
	private function warn(DateTime $now): void {
		$until = (clone $now)->add(new DateInterval('P1D'));
		$from  = $this->warnFrom(now: $now);

		try {
			$this->expiry->warnEnding(from: $from, to: $until);
			$this->appConfig->setValueInt(AppIdentity::APP_ID, self::WARNED_UNTIL_KEY, $until->getTimestamp());
		} catch (Throwable $exception) {
			$this->logger->error(
				'Keepiq: share expiry warning failed: ' . $exception->getMessage(),
				['exception' => $exception, 'app' => 'keepiq']
			);
		}
	}//end warn()

	/**
	 * Where the warning window starts: now, or the end of the previous window when that is later.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return DateTime
	 */
	private function warnFrom(DateTime $now): DateTime {
		$saved = $this->appConfig->getValueInt(AppIdentity::APP_ID, self::WARNED_UNTIL_KEY, 0);
		if ($saved > $now->getTimestamp()) {
			return (new DateTime())->setTimestamp($saved);
		}

		return $now;
	}//end warnFrom()
}//end class
