<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/** In app notifications for the user and the admins plus an optional email. */
class AlertService {
	public function __construct(
		private IManager $notifications,
		private IGroupManager $groups,
		private IUserManager $users,
		private IMailer $mailer,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
		private ChannelService $channels,
	) {
	}

	public function incident(string $uid, int $incidentId, int $score, bool $frozen, string $email, array $incident = []): void {
		$recipients = [$uid];
		foreach ($this->groups->get('admin')?->getUsers() ?? [] as $a) {
			$recipients[] = $a->getUID();
		}
		foreach (array_unique($recipients) as $r) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp('rewind')->setUser($r)->setDateTime(new \DateTime())->setObject('incident', (string)$incidentId)
					->setSubject($frozen ? 'incident_frozen' : 'incident_watch', ['uid' => $uid, 'score' => $score]);
				$this->notifications->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind notification failed: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
		if ($email !== '') {
			$this->mail($email, $uid, $incidentId, $score, $frozen);
		}
		$this->channels->notify($frozen ? 'incident.frozen' : 'incident.detected', $incident + ['id' => $incidentId, 'uid' => $uid, 'score' => $score], $frozen);
	}

	/** lockdown started or lifted: notify the admins (in app, e-mail, channels) */
	public function lockdown(string $uid, string $by, bool $started, int $incidentId, string $email): void {
		foreach ($this->groups->get('admin')?->getUsers() ?? [] as $a) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp('rewind')->setUser($a->getUID())->setDateTime(new \DateTime())->setObject('lockdown', $uid . ($started ? '' : '-lifted'))->setSubject($started ? 'lockdown_started' : 'lockdown_lifted', ['uid' => $uid, 'by' => $by]);
				$this->notifications->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind notification failed: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
		if ($started && $email !== '') {
			try {
				$m = $this->mailer->createMessage();
				$m->setTo([$email]);
				$m->setSubject('[Rewind] Lockdown: ' . $uid);
				$m->setPlainBody("The account \"$uid\" was locked down by $by: writes frozen, app passwords and sessions revoked, public links disabled.\n\n" . $this->urls->linkToRouteAbsolute('rewind.page.index') . "#incident/$incidentId\n");
				$this->mailer->send($m);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind mail failed: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
		$this->channels->notify($started ? 'lockdown.started' : 'lockdown.lifted', ['id' => $incidentId, 'uid' => $uid, 'score' => 100, 'status' => $started ? 'frozen' : 'lifted', 'reasons' => ['lockdown'], 'client' => ''], true);
	}

	public function mail(string $to, string $uid, int $incidentId, int $score, bool $frozen): void {
		try {
			$link = $this->urls->linkToRouteAbsolute('rewind.page.index') . '#incident/' . $incidentId;
			$m = $this->mailer->createMessage();
			$m->setTo([$to]);
			$m->setSubject($frozen ? '[Rewind] Ransomware shield: ' . $uid . ' frozen' : '[Rewind] Suspicious activity: ' . $uid);
			$m->setPlainBody(($frozen ? "The account or device of \"$uid\" was frozen (read only).\n" : "Suspicious file activity of \"$uid\" detected.\n")
				. "Score: $score / 100\n\nDetails and one-click rewind:\n$link\n");
			$this->mailer->send($m);
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind mail failed: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}

	/** weekly coverage check: notify the admins while it is bad, remove the notification once it is fixed */
	public function coverage(bool $bad, array $problems): void {
		$n = $this->notifications->createNotification();
		$n->setApp('rewind')->setObject('coverage', 'server');
		$this->notifications->markProcessed($n);
		if (!$bad) {
			return;
		}
		foreach ($this->groups->get('admin')?->getUsers() ?? [] as $a) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp('rewind')->setUser($a->getUID())->setDateTime(new \DateTime())->setObject('coverage', 'server')
					->setSubject('coverage_bad', ['problems' => implode(',', $problems)]);
				$this->notifications->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind notification failed: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
	}

	/** remove notifications of an incident (after rewind or dismissal) */
	public function clear(int $incidentId): void {
		$n = $this->notifications->createNotification();
		$n->setApp('rewind')->setObject('incident', (string)$incidentId);
		$this->notifications->markProcessed($n);
	}
}
