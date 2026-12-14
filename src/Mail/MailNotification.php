<?php declare(strict_types = 1);

namespace Contributte\Notifier\Mail;

use Nette\Mail\Message;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

/**
 * Notification which creates its own e-mail message (e.g. with an HTML body rendered by Latte), counterpart of the Symfony Notifier e-mail notification
 *
 * The channel adds the sender and the recipient, if the message has none. Returning null falls back to the default message.
 */
interface MailNotification
{

	public function asMailMessage(EmailRecipientInterface $recipient, string|null $transport = null): Message|null;

}
