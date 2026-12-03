<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Notification;

use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(private IFactory $l10n, private IURLGenerator $urls) {
	}

	public function getID(): string {
		return 'rewind';
	}

	public function getName(): string {
		return 'Rewind';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== 'rewind') {
			throw new UnknownNotificationException();
		}
		$p = $notification->getSubjectParameters();
		if ($notification->getSubject() === 'coverage_bad') {
			$texts = [
				'de' => ['Rewind: Versionen oder Papierkorb reichen nicht für ein Zurückspulen', 'Öffne die Abdeckung in den Rewind-Einstellungen: dort stehen die empfohlenen Werte.'],
				'it' => ['Rewind: versioni o cestino non bastano per riavvolgere', 'Apri la copertura nelle impostazioni di Rewind: trovi i valori consigliati.'],
			][substr($languageCode, 0, 2)] ?? ['Rewind: versions or trash bin do not keep enough to rewind', 'Open the coverage check in the Rewind settings for the recommended values.'];
			$notification->setParsedSubject($texts[0])->setParsedMessage($texts[1])
				->setLink($this->urls->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'rewind']))
				->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath('rewind', 'app-dark.svg')));
			return $notification;
		}
		if (in_array($notification->getSubject(), ['lockdown_started', 'lockdown_lifted'], true)) {
			$on = $notification->getSubject() === 'lockdown_started';
			$u = (string)($p['uid'] ?? '');
			$texts = [
				'de' => [$on ? 'Lockdown für „%s“ ausgelöst' : 'Lockdown für „%s“ aufgehoben', $on ? 'Schreibzugriff eingefroren, App-Passwörter und Sitzungen widerrufen, öffentliche Links deaktiviert.' : 'Der Schreibzugriff ist wieder erlaubt.'],
				'it' => [$on ? 'Lockdown attivato per «%s»' : 'Lockdown revocato per «%s»', $on ? 'Scrittura bloccata, password app e sessioni revocate, link pubblici disattivati.' : 'La scrittura è di nuovo consentita.'],
			][substr($languageCode, 0, 2)] ?? [$on ? 'Lockdown started for "%s"' : 'Lockdown lifted for "%s"', $on ? 'Writes frozen, app passwords and sessions revoked, public links disabled.' : 'Writes are allowed again.'];
			$notification->setParsedSubject(sprintf($texts[0], $u))->setParsedMessage($texts[1])->setLink($this->urls->linkToRouteAbsolute('rewind.page.index'))
				->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath('rewind', 'app.svg')));
			return $notification;
		}
		$uid = (string)($p['uid'] ?? '');
		$frozen = $notification->getSubject() === 'incident_frozen';
		$texts = [
			'de' => [$frozen ? 'Ransomware-Schutz hat „%s“ eingefroren' : 'Verdächtige Dateiaktivität bei „%s“', 'Öffnen und mit einem Klick zurückspulen.'],
			'it' => [$frozen ? 'Lo scudo anti-ransomware ha bloccato «%s»' : 'Attività sospetta sui file di «%s»', 'Apri e torna indietro con un clic.'],
		][substr($languageCode, 0, 2)] ?? [$frozen ? 'Ransomware shield froze "%s"' : 'Suspicious file activity of "%s"', 'Open and rewind with one click.'];
		$notification->setParsedSubject(sprintf($texts[0], $uid))->setParsedMessage($texts[1])
			->setLink($this->urls->linkToRouteAbsolute('rewind.page.index') . '#incident/' . $notification->getObjectId())
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath('rewind', 'app.svg')));
		return $notification;
	}
}
