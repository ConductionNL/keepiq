<?php

/**
 * Keepiq Link Share Contacts Controller
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Event\LinkShare\LinkShareContactsRequestedEvent;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The contact persons the share dialog may pick as recipient.
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-sender-picks-the-recipient-from-the-contact-persons-req-kss-009
 */
class LinkShareContactsController extends OCSController {
	/**
	 * The shortest search text that asks.
	 */
	private const MIN_SEARCH = 2;

	/**
	 * At most this many contacts per answer.
	 */
	private const MAX_ROWS = 20;

	/**
	 * Constructor.
	 *
	 * @param IRequest         $request     The request object
	 * @param IEventDispatcher $dispatcher  The event dispatcher
	 * @param IUserSession     $userSession The user session
	 * @param LoggerInterface  $logger      The logger
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IEventDispatcher $dispatcher,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Contact persons matching the search text, as the app that keeps them answers for the signed-in user.
	 *
	 * @param string $search The search text
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse `{ contacts: [{name, email, phone, organisation}], answered: bool }`
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-sender-picks-the-recipient-from-the-contact-persons-req-kss-009
	 *
	 * @no-admin-idor-exempt no object id; the answering app reads its contact persons as this user, with this user's rights.
	 */
	#[NoAdminRequired]
	public function index(string $search=''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$search = mb_substr(trim($search), 0, 100);
		if (mb_strlen($search) < self::MIN_SEARCH) {
			return new JSONResponse(data: ['contacts' => [], 'answered' => false]);
		}

		$event = new LinkShareContactsRequestedEvent(requestingUid: $user->getUID(), search: $search);
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (Throwable $e) {
			// A failing listener reads as no answer: the dialog falls back to typing the recipient.
			$this->logger->warning('Link share contact search failed: '.$e->getMessage(), ['app' => AppIdentity::APP_ID]);
			return new JSONResponse(data: ['contacts' => [], 'answered' => false]);
		}

		if ($event->getRefusedCount() > 0) {
			$this->logger->info('Link share contact search refused '.$event->getRefusedCount().' malformed row(s).', ['app' => AppIdentity::APP_ID]);
		}

		return new JSONResponse(
			data: [
				'contacts' => array_slice($event->getRows(), 0, self::MAX_ROWS),
				'answered' => $event->isAnswered(),
			]
		);
	}//end index()
}//end class
