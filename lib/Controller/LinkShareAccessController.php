<?php

/**
 * Keepiq Link Share Access Controller
 *
 * Public (unauthenticated) API controller for the two-phase link share
 * access protocol used by the external recipient's browser.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\LinkShareServiceInterface;
use OCA\Keepiq\Service\LinkShareAboutService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Throwable;

/**
 * Public API controller for link share access (Phase 1 + Phase 2).
 */
class LinkShareAccessController extends OCSController {
	/**
	 * Constructor for LinkShareAccessController.
	 *
	 * @param IRequest $request The request object
	 * @param LinkShareServiceInterface $linkShareService The link share service
	 * @param LinkShareAboutService     $aboutService     What the recipient reads before the passphrase
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private LinkShareServiceInterface $linkShareService,
		private LinkShareAboutService $aboutService,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * What a live link share is, read before the passphrase.
	 *
	 * It answers the sender, label, type, recipient, environment, expiry and note. Never the value, and no use or attempt is counted.
	 * A dead token gets the same generic 404 as the snapshot fetch.
	 *
	 * @param string $token The access token
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 15, period: 60)]
	public function about(string $token): JSONResponse {
		return $this->payloadOrNotFound(read: fn (): array => $this->aboutService->about(token: $token));
	}//end about()

	/**
	 * Phase 1: fetch the encrypted blob and salt for a token.
	 *
	 * Each fetch counts as one use and one attempt before the blob is
	 * returned. Every error case returns a uniform 404 with a generic
	 * message to prevent token enumeration.
	 *
	 * @param string $token The access token
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/implement-link-sharing/tasks.md#task-4.2
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 15, period: 60)]
	public function show(string $token): JSONResponse {
		return $this->payloadOrNotFound(read: fn (): array => $this->linkShareService->serve(token: $token));
	}//end show()

	/**
	 * Phase 2: confirm a successful client-side decryption.
	 *
	 * Resets the attempts; the use was counted when the blob was served.
	 *
	 * @param string $token The access token
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/implement-link-sharing/tasks.md#task-4.2
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 15, period: 60)]
	public function confirm(string $token): JSONResponse {
		try {
			$linkShare = $this->linkShareService->confirmAccess(token: $token);
		} catch (Throwable) {
			return self::notFound();
		}

		return new JSONResponse(
			data: [
				'usageCount' => $linkShare->getUsageCount(),
				'usageLimit' => $linkShare->getUsageLimit(),
				'remaining' => max(0, ($linkShare->getUsageLimit() - $linkShare->getUsageCount())),
			]
		);
	}//end confirm()
	/**
	 * The payload a read returns, or the uniform 404 when the token is not live.
	 * Every error answers the same, so a token cannot be enumerated.
	 *
	 * @param callable(): array $read The read for this token
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-link-sharing/tasks.md#task-4.2
	 */
	private function payloadOrNotFound(callable $read): JSONResponse {
		try {
			return new JSONResponse(data: $read());
		} catch (Throwable) {
			return self::notFound();
		}
	}//end payloadOrNotFound()

	/**
	 * The generic 404 of every dead, unknown, used or revoked token.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-link-sharing/tasks.md#task-4.2
	 */
	private static function notFound(): JSONResponse {
		return new JSONResponse(
			data: ['message' => 'Link not found or expired'],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end notFound()
}//end class
