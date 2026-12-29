<?php declare(strict_types = 1);

namespace Tests\Fixtures\Docs;

use Contributte\Notifier\Mail\MailNotification;
use Nette\Mail\Message;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

final class OrderShippedNotification extends Notification implements MailNotification
{

	public function asMailMessage(EmailRecipientInterface $recipient, ?string $transport = null): Message
	{
		return (new Message())
			->setSubject($this->getSubject())
			->setHtmlBody('<p>' . htmlspecialchars($this->getContent()) . '</p>');
	}

}
