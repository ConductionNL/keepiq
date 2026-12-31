<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 * @author   Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\SecretMapper;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The mail a link share's recipient gets (REQ-KSR-001, REQ-KSR-005): from the
 * verified sender named "Conduction", Reply-To the staff member, naming the
 * recipient, label, type, environment and expiry, one button and the plain
 * link, how to check it, a signature and a footer whose company lines come
 * from app config. It never carries the secret, the passphrase or a field
 * value: the link share holds only an encrypted snapshot, and this class
 * reads only its plain-text metadata.
 *
 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-recipient-gets-a-mail-from-conduction-without-the-secret-req-ksr-001
 */
class LinkShareMail {
	use ReadsSecretLabel;


	/**
	 * The sender's name on every share mail.
	 */
	public const SENDER_NAME = 'Conduction';

	/**
	 * App config keys of the footer lines, in their order.
	 */
	public const FOOTER_KEYS = ['mail_footer_kvk', 'mail_footer_address', 'mail_footer_support_phone'];

	/**
	 * @param IMailer         $mailer        Nextcloud's mailer
	 * @param IAppConfig      $appConfig     The footer lines
	 * @param IUserManager    $userManager   The staff member's name and address
	 * @param SecretMapper    $secretMapper  The label and type
	 * @param IL10N           $l10n          The mail's words
	 * @param LoggerInterface $logger        A failed send, without its content
	 */
	public function __construct(
		private IMailer $mailer,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private SecretMapper $secretMapper,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Send the share mail when the link share names a recipient address.
	 *
	 * @param LinkShare $linkShare The created link share
	 * @param string    $linkUrl   The absolute link
	 *
	 * @return bool True when a mail was sent
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-recipient-gets-a-mail-from-conduction-without-the-secret-req-ksr-001
	 */
	public function send(LinkShare $linkShare, string $linkUrl): bool {
		$to = trim((string) $linkShare->getRecipientEmail());
		if ($to === '' || $this->mailer->validateMailAddress($to) === false) {
			return false;
		}

		try {
			$message = $this->mailer->createMessage();
			$message->setFrom([$this->senderAddress() => self::SENDER_NAME]);
			$message->setTo([$to => trim((string) $linkShare->getRecipientName())]);
			$this->addReplyTo(message: $message, linkShare: $linkShare);
			$message->useTemplate($this->render(linkShare: $linkShare, linkUrl: $linkUrl));
			$this->mailer->send($message);
		} catch (Throwable $e) {
			// Only the class of the failure: the mail's words name the recipient.
			$this->logger->warning('Keepiq: the share mail for link share {id} was not sent ({error})', ['id' => $linkShare->getId(), 'error' => $e::class]);
			return false;
		}

		return true;
	}//end send()

	/**
	 * Let a reply reach the staff member who made the link share, when they have an address.
	 *
	 * @param IMessage  $message   The share mail
	 * @param LinkShare $linkShare The link share
	 *
	 * @return void
	 */
	private function addReplyTo(IMessage $message, LinkShare $linkShare): void {
		$staff = $this->userManager->get($linkShare->getCreatedBy());
		$reply = $staff?->getEMailAddress();
		if ($reply === null || $reply === '') {
			return;
		}

		$message->setReplyTo([$reply => $staff->getDisplayName()]);
	}//end addReplyTo()

	/**
	 * The share mail's template.
	 *
	 * @param LinkShare $linkShare The link share
	 * @param string    $linkUrl   The absolute link
	 *
	 * @return IEMailTemplate
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-share-mail-tells-how-to-check-it-and-takes-its-company-data-from-configuration-req-ksr-005
	 */
	public function render(LinkShare $linkShare, string $linkUrl): IEMailTemplate {
		$l     = $this->l10n;
		// A deleted secret leaves the mail without a label.
		[$label, $type] = $this->secretLabelAndType(secretId: $linkShare->getSecretId());

		$staff     = $this->userManager->getDisplayName($linkShare->getCreatedBy()) ?? self::SENDER_NAME;
		$recipient = trim((string) $linkShare->getRecipientName());

		$template = $this->mailer->createEMailTemplate(emailId: AppIdentity::APP_ID.'.linkShare', data: ['linkShareId' => $linkShare->getId()]);
		$template->setSubject($l->t('%s shared access with you', [$staff]));
		$template->addHeader();
		$greeting  = $l->t('Hello,');
		if ($recipient !== '') {
			$greeting = $l->t('Hello %s,', [$recipient]);
		}

		$template->addHeading($greeting);
		$template->addBodyText($l->t('%s shared access with you through Keepiq. The link works once.', [$staff]));

		$rows = [
			$l->t('Label')       => $label,
			$l->t('Type')        => $type,
			$l->t('Environment') => $linkShare->getEnvironment(),
			$l->t('Valid until') => $linkShare->getExpiresAt()?->format('Y-m-d H:i'),
		];
		foreach ($rows as $name => $value) {
			if ($value !== null && trim((string) $value) !== '') {
				$template->addBodyListItem(text: trim((string) $value), metaInfo: $name);
			}
		}

		$template->addBodyButton(text: $l->t('Open the link'), url: $linkUrl);
		$template->addBodyText($l->t('Or copy this link into your browser: %s', [$linkUrl]));
		$template->addBodyText($l->t('You get the passphrase from %s in another way, never in this mail.', [$staff]));
		$template->addBodyText($l->t('Not sure this mail is from Conduction? Reply to it, or call us before you open the link.'));
		$template->addBodyText($l->t('Kind regards, %s', [$staff]));
		$template->addFooter(text: $this->footer());

		return $template;
	}//end render()

	/**
	 * The footer: "Conduction" and the company lines app config holds; a line
	 * whose value is empty is left out.
	 *
	 * @return string
	 */
	private function footer(): string {
		$lines = [self::SENDER_NAME];
		foreach (self::FOOTER_KEYS as $key) {
			$value = trim($this->appConfig->getValueString(app: AppIdentity::APP_ID, key: $key));
			if ($value === '') {
				continue;
			}

			$lines[] = match ($key) {
				'mail_footer_kvk'           => $this->l10n->t('KvK %s', [$value]),
				'mail_footer_support_phone' => $this->l10n->t('Support %s', [$value]),
				default                     => $value,
			};
		}

		return implode(' · ', $lines);
	}//end footer()

	/**
	 * The instance's verified sender address (its mail_from_address at mail_domain).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-recipient-gets-a-mail-from-conduction-without-the-secret-req-ksr-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OCP\Util::getDefaultEmailAddress() is the
	 * public API for the instance's verified sender; OCP offers no injectable service for it.
	 */
	protected function senderAddress(): string {
		return Util::getDefaultEmailAddress(user_part: 'noreply');
	}//end senderAddress()
}//end class
