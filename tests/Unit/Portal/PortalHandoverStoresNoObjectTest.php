<?php

/**
 * Unit test that keeps the handover code clear of OpenRegister: a handover's
 * label, status and expiry live only in keepiq's own tables, so the portal
 * read path can never leave them in the object store.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Portal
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

namespace OCA\Keepiq\Tests\Unit\Portal;

use PHPUnit\Framework\TestCase;

/**
 * The handover code names no OpenRegister class (portal-handover, "The portal reads,
 * portaliq stores nothing", board conduction/PtCredentials). Portaliq's side, that it
 * relays the list and writes nothing, is portaliq's
 * ContributionControllerHandoverListStoresNothingTest.
 *
 * @coversNothing The subject is the source of the handover classes, not their behaviour.
 */
class PortalHandoverStoresNoObjectTest extends TestCase {

	private const ROOT = __DIR__.'/../../../lib';

	/**
	 * An OpenRegister namespace, or the app id as a quoted string.
	 */
	private const PATTERN = '/OCA\\\\OpenRegister\\\\|[\'"]openregister[\'"]/i';

	/**
	 * The files the handover read and write paths are made of.
	 *
	 * @return list<string> Absolute paths.
	 */
	private static function handoverFiles(): array {
		$files = array_merge(
			glob(self::ROOT.'/Service/Handover/*.php'),
			glob(self::ROOT.'/Portal/*.php'),
			glob(self::ROOT.'/Db/Handover*.php'),
			[self::ROOT.'/Controller/PortalHandoverController.php']
		);
		sort($files);

		return $files;
	}//end handoverFiles()

	/**
	 * No handover file uses, imports or calls an OpenRegister class or service.
	 *
	 * @return void
	 */
	public function testNoHandoverFileNamesOpenRegister(): void {
		$files = self::handoverFiles();
		$this->assertGreaterThan(expected: 20, actual: count($files), message: 'the handover files are found');
		$this->assertContains(needle: realpath(self::ROOT.'/Service/Handover/PortalHandoverList.php'), haystack: array_map('realpath', $files));

		$naming = [];
		foreach ($files as $file) {
			$source = (string) file_get_contents($file);
			if (preg_match(self::PATTERN, $source) === 1) {
				$naming[] = basename($file);
			}
		}

		$this->assertSame(expected: [], actual: $naming, message: 'handover files that name OpenRegister');
	}//end testNoHandoverFileNamesOpenRegister()

	/**
	 * The check finds OpenRegister when it is there, so a green run means something.
	 *
	 * @return void
	 */
	public function testTheCheckFindsOpenRegisterWhenItIsThere(): void {
		$pattern = self::PATTERN;

		$this->assertSame(expected: 1, actual: preg_match($pattern, 'use OCA\\OpenRegister\\Service\\ObjectService;'));
		$this->assertSame(expected: 1, actual: preg_match($pattern, "\$this->appManager->isEnabledForUser('openregister')"));
		$this->assertSame(expected: 0, actual: preg_match($pattern, 'use OCA\\Keepiq\\Db\\HandoverItemMapper;'));
	}//end testTheCheckFindsOpenRegisterWhenItIsThere()
}//end class
