<?php declare(strict_types = 1);

namespace Contributte\Notifier\Mail;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\Notifier\Transport\TransportInterface;

/**
 * Notifier channel sending notifications as e-mails by nette/mail, counterpart of the Symfony Notifier e-mail channel
 */
final class MailChannel implements ChannelInterface
{

	public function __construct(
		private readonly TransportInterface|null $transport = null,
		private readonly MessageBusInterface|null $bus = null,
		private readonly string|null $from = null,
		private readonly string|null $subjectPrefix = null,
	)
	{
		if ($transport === null && $bus === null) {
			throw new LogicException(sprintf('"%s" needs a Transport or a Bus but both cannot be "null".', self::class));
		}
	}

	public function notify(Notification $notification, RecipientInterface $recipient, string|null $transportName = null): void
	{
		if (!$recipient instanceof EmailRecipientInterface) {
			throw new LogicException(sprintf('The "%s" channel needs a recipient with an e-mail address.', self::class));
		}

		$mail = null;
		if ($notification instanceof MailNotification) {
			$mail = $notification->asMailMessage($recipient, $transportName);
		}

		if ($mail !== null) {
			// Notification may return the same e-mail for more recipients
			$message = new MailMessage(clone $mail, $notification);
		} else {
			$message = MailMessage::fromNotification($notification, $recipient);
			if ($this->subjectPrefix !== null) {
				$message->getMessage()->setSubject($this->subjectPrefix . $message->getSubject());
			}
		}

		$mail = $message->getMessage();
		// The header is checked instead of getFrom(), which ignores a From header set as a string
		if ($mail->getHeader('From') === null) {
			if ($this->from === null) {
				throw new LogicException(sprintf('To send the "%s" notification by email, you must configure the "mail.from" option of the notifier extension, or set a "From" header in the "asMailMessage()" method.', get_debug_type($notification)));
			}

			$mail->setFrom($this->from);
		}

		if ($mail->getHeader('To') === null) {
			if ($recipient->getEmail() === '') {
				throw new InvalidArgumentException(sprintf('"%s" needs a recipient e-mail address, it cannot be empty.', self::class));
			}

			$mail->addTo($recipient->getEmail());
		}

		$message->transport($transportName);

		if ($this->bus === null) {
			assert($this->transport !== null);
			$this->transport->send($message);
		} else {
			$this->bus->dispatch($message);
		}
	}

	public function supports(Notification $notification, RecipientInterface $recipient): bool
	{
		return $recipient instanceof EmailRecipientInterface;
	}

}
