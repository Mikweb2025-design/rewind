<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\SignedWebhook;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Alert channels besides e-mail (0.4.0): a signed webhook (HMAC-SHA256) and an ntfy style push. Messages go through a small
 * outbox: the first delivery happens right after the response was sent, failures are retried with backoff by DeliveryJob.
 * Payloads carry counts, scores and reasons, never file contents (and only redacted names).
 */
class ChannelService {
	private static bool $shutdownRegistered = false;

	public function __construct(private IDBConnection $db, private Config $config, private IClientService $http, private IURLGenerator $urls, private LoggerInterface $logger, private ChainService $chain) {
	}

	public function configured(): array {
		return ['webhook' => (string)$this->config->get('webhook_url') !== '' && (string)$this->config->get('webhook_secret') !== '',
			'ntfy' => (string)$this->config->get('ntfy_topic') !== ''];
	}

	/** @param array $incident IncidentService shape (or a lockdown / drill summary with the same keys) */
	public function notify(string $event, array $incident, bool $important): void {
		$ch = $this->configured();
		if (!$ch['webhook'] && !$ch['ntfy']) {
			return;
		}
		if (!$important && $this->config->get('channel_level') === 'frozen') {
			return;
		}
		$link = $this->urls->linkToRouteAbsolute('rewind.page.index') . (isset($incident['id']) ? '#incident/' . (int)$incident['id'] : '');
		$now = time();
		if ($ch['webhook']) {
			$p = SignedWebhook::payload($incident, $event) + ['link' => $link, 'instance' => $this->urls->getBaseUrl(), 'time' => $now, 'anchor' => $this->chain->lastAnchor()];
			$this->enqueue('webhook', $event, $p, $now);
		}
		if ($ch['ntfy']) {
			$uid = (string)($incident['uid'] ?? '');
			$title = ($important ? '[Rewind] ' : '[Rewind] ') . match (true) {
				str_starts_with($event, 'lockdown') => 'Lockdown: ' . $uid,
				$important => 'Shield acted: ' . $uid,
				default => 'Suspicious activity: ' . $uid,
			};
			$reasons = implode(', ', (array)($incident['reasons'] ?? []));
			$msg = trim('Score ' . (int)($incident['score'] ?? 0) . '/100' . ($reasons !== '' ? ' · ' . $reasons : '') . "\n" . $link);
			$n = SignedWebhook::ntfy($title, $msg, $important ? 5 : 3, [$important ? 'rotating_light' : 'warning', 'lock']);
			$this->enqueue('ntfy', $event, ['title' => $title, 'message' => $msg, 'headers' => $n['headers'], 'body' => $n['body']], $now);
		}
		$this->flushAfterResponse();
	}

	private function enqueue(string $channel, string $event, array $payload, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('rw_outbox')->values(['channel' => $q->createNamedParameter($channel), 'event' => $q->createNamedParameter(mb_substr($event, 0, 32)), 'payload' => $q->createNamedParameter(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)),
			'attempts' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT), 'next_try' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'status' => $q->createNamedParameter('pending'), 'created' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
		return $q->getLastInsertId();
	}

	/** deliver after the HTTP response left (a slow receiver must never slow down a file operation) */
	private function flushAfterResponse(): void {
		if (self::$shutdownRegistered) {
			return;
		}
		self::$shutdownRegistered = true;
		register_shutdown_function(function (): void {
			if (function_exists('fastcgi_finish_request')) {
				@fastcgi_finish_request();
			}
			try {
				$this->deliverDue(time(), 6);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind channels: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		});
	}

	/** delivers what is due; returns the number of successful deliveries */
	public function deliverDue(int $now, int $limit = 20): int {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_outbox')->where($q->expr()->eq('status', $q->createNamedParameter('pending')))->andWhere($q->expr()->lte('next_try', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		$ok = 0;
		foreach ($q->executeQuery()->fetchAll() as $row) {
			$attempt = (int)$row['attempts'] + 1;
			$err = $this->send((string)$row['channel'], (string)$row['event'], json_decode((string)$row['payload'], true) ?: [], (int)$row['id']);
			$u = $this->db->getQueryBuilder();
			$u->update('rw_outbox')->set('attempts', $u->createNamedParameter($attempt, IQueryBuilder::PARAM_INT));
			if ($err === null) {
				$u->set('status', $u->createNamedParameter('sent'))->set('last_error', $u->createNamedParameter(null));
				$ok++;
			} else {
				$wait = SignedWebhook::retrySchedule($attempt, (int)$row['id']);
				$u->set('last_error', $u->createNamedParameter(mb_substr($err, 0, 190)));
				if ($wait === null) {
					$u->set('status', $u->createNamedParameter('dead'));
				} else {
					$u->set('next_try', $u->createNamedParameter($now + $wait, IQueryBuilder::PARAM_INT));
				}
			}
			$u->where($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		return $ok;
	}

	public function purge(int $before): void {
		$q = $this->db->getQueryBuilder();
		$q->delete('rw_outbox')->where($q->expr()->neq('status', $q->createNamedParameter('pending')))->andWhere($q->expr()->lt('created', $q->createNamedParameter($before, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @return ?string null on success, else a short error */
	private function send(string $channel, string $event, array $payload, int $id): ?string {
		try {
			$client = $this->http->newClient();
			if ($channel === 'webhook') {
				$url = (string)$this->config->get('webhook_url');
				$body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
				$headers = SignedWebhook::sign($body, (string)$this->config->get('webhook_secret'), time(), $event, 'rw-' . $id);
				$r = $client->post($url, ['body' => $body, 'headers' => $headers, 'timeout' => 8, 'connect_timeout' => 4, 'allow_redirects' => false]);
			} else {
				$base = rtrim((string)$this->config->get('ntfy_server'), '/');
				$headers = (array)($payload['headers'] ?? []);
				if ((string)$this->config->get('ntfy_token') !== '') {
					$headers['Authorization'] = 'Bearer ' . $this->config->get('ntfy_token');
				}
				$r = $client->post($base . '/' . rawurlencode((string)$this->config->get('ntfy_topic')), ['body' => (string)($payload['body'] ?? $payload['message'] ?? ''), 'headers' => $headers, 'timeout' => 8, 'connect_timeout' => 4, 'allow_redirects' => false]);
			}
			$code = $r->getStatusCode();
			return $code >= 200 && $code < 300 ? null : 'http ' . $code;
		} catch (\Throwable $e) {
			return preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 150)) ?: 'error';
		}
	}

	/** admin "test" button: delivers at once and tells the result */
	public function test(string $channel, string $by): array {
		$now = time();
		$link = $this->urls->linkToRouteAbsolute('rewind.page.index');
		if ($channel === 'webhook') {
			if (!$this->configured()['webhook']) {
				return ['ok' => false, 'error' => 'not_configured'];
			}
			$p = SignedWebhook::payload(['id' => 0, 'uid' => $by, 'client' => 'test', 'status' => 'test', 'score' => 0, 'reasons' => ['test']], 'test') + ['link' => $link, 'instance' => $this->urls->getBaseUrl(), 'time' => $now, 'anchor' => $this->chain->lastAnchor()];
			$err = $this->send('webhook', 'test', $p, 0);
		} else {
			if (!$this->configured()['ntfy']) {
				return ['ok' => false, 'error' => 'not_configured'];
			}
			$n = SignedWebhook::ntfy('[Rewind] Test', 'This is a test message from Rewind. ' . $link, 3, ['white_check_mark']);
			$err = $this->send('ntfy', 'test', ['headers' => $n['headers'], 'body' => $n['body']], 0);
		}
		return $err === null ? ['ok' => true] : ['ok' => false, 'error' => $err];
	}

	public function stats(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('status')->selectAlias($q->func()->count('*'), 'n')->from('rw_outbox')->groupBy('status');
		$out = ['pending' => 0, 'sent' => 0, 'dead' => 0];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$out[(string)$r['status']] = (int)$r['n'];
		}
		return $out;
	}
}
