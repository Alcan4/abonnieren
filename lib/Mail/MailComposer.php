<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Mail;

use OCA\Filebell\Model\FileEvent;
use OCA\Filebell\Service\Languages;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;

/** Writes the emails, in the language and time zone of the reader. */
class MailComposer {
	public function __construct(
		private IMailer $mailer,
		private Languages $languages,
		private IDateTimeFormatter $dates,
		private IDateTimeZone $zones,
		private IUserManager $users,
		private IURLGenerator $urls,
		private IConfig $config,
	) {
	}

	/** @param non-empty-list<array<string,mixed>> $items queue rows, oldest first */
	public function compose(IUser $reader, array $items): IEMailTemplate {
		$l = $this->languages->forUser($reader);
		$zone = $this->zones->getTimeZone(false, $reader->getUID());
		$single = count($items) === 1;
		$title = $single
			? $this->headline($l, $items[0])
			: $this->summary($l, $items);

		$mail = $this->mailer->createEMailTemplate('filebell.events', []);
		$mail->setSubject($single ? $title . ': ' . $this->name($items[0]) : $title);
		$mail->addHeader();
		$mail->addHeading($title);
		foreach ($items as $item) {
			$when = $this->dates->formatDateTime((int)$item['created_at'], 'medium', 'short', $zone, $l);
			$meta = $single ? '' : $this->headline($l, $item) . ' · ';
			$meta .= $l->t('%1$s, %2$s', [$this->actor($l, $item), $when]);
			// HTML and plain text are passed separately: the template escapes neither.
			$mail->addBodyListItem(
				htmlspecialchars((string)$item['path'], ENT_QUOTES | ENT_SUBSTITUTE),
				htmlspecialchars($meta, ENT_QUOTES | ENT_SUBSTITUTE),
				'',
				$this->oneLine((string)$item['path']),
				$this->oneLine($meta),
			);
		}
		if ($single && (string)$items[0]['link'] !== '') {
			$mail->addBodyButton((int)$items[0]['is_folder'] === 1 ? $l->t('Open folder') : $l->t('Open file'), $this->link($items[0]));
		} else {
			$mail->addBodyButton($l->t('Manage subscriptions'), $this->overviewLink($items[0]));
		}
		$mail->addFooter('', $l->getLanguageCode());
		return $mail;
	}

	private function headline(IL10N $l, array $item): string {
		$folder = (int)$item['is_folder'] === 1;
		return match (FileEvent::from((int)$item['event'])) {
			FileEvent::Upload => $folder ? $l->t('New folder') : $l->t('New file'),
			FileEvent::Change => $l->t('File changed'),
			FileEvent::Delete => $folder ? $l->t('Folder deleted') : $l->t('File deleted'),
			FileEvent::Download => $folder ? $l->t('Folder downloaded') : $l->t('File downloaded'),
		};
	}

	private function summary(IL10N $l, array $items): string {
		$count = count($items);
		$kinds = array_unique(array_column($items, 'event'));
		if (count($kinds) > 1) {
			return $l->n('%n event in your files', '%n events in your files', $count);
		}
		return match (FileEvent::from((int)$items[0]['event'])) {
			FileEvent::Upload => $l->n('%n new item', '%n new items', $count),
			FileEvent::Change => $l->n('%n file changed', '%n files changed', $count),
			FileEvent::Delete => $l->n('%n item deleted', '%n items deleted', $count),
			FileEvent::Download => $l->n('%n item downloaded', '%n items downloaded', $count),
		};
	}

	private function actor(IL10N $l, array $item): string {
		$userId = (string)$item['actor_id'];
		if ($userId !== '') {
			return $l->t('by %s', [$this->users->getDisplayName($userId) ?? $userId]);
		}
		return (int)$item['via_link'] === 1 ? $l->t('through a public link') : $l->t('by an unknown source');
	}

	private function name(array $item): string {
		return $this->oneLine(basename((string)$item['path']) ?: '/');
	}

	private function oneLine(string $text): string {
		return trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
	}

	/** Background jobs only know the server's address if the administrator has set it. */
	private function link(array $item): string {
		return $this->knowsOwnAddress()
			? $this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $item['file_id']])
			: (string)$item['link'];
	}

	private function overviewLink(array $item): string {
		$link = $this->urls->linkToRouteAbsolute('filebell.page.index');
		if ($this->knowsOwnAddress() || (string)$item['link'] === '') {
			return $link;
		}
		// Same server as the stored file link, which came from a real request.
		return (string)preg_replace('~/(index\.php/)?f/\d+$~', '/index.php/apps/filebell/', (string)$item['link']);
	}

	private function knowsOwnAddress(): bool {
		$host = parse_url($this->config->getSystemValueString('overwrite.cli.url'), PHP_URL_HOST);
		return is_string($host) && $host !== 'localhost';
	}
}
