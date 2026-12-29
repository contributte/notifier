<?php declare(strict_types = 1);

namespace Contributte\Notifier\Mail;

use Nette\Mail\Message;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Message\FromNotificationInterface;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

/**
 * Notifier message wrapping a Nette mail message, counterpart of the Symfony Notifier e-mail message
 */
final class MailMessage implements MessageInterface, FromNotificationInterface
{

	private string|null $transport = null;

	public function __construct(
		private readonly Message $message,
		private readonly Notification|null $notification = null,
	)
	{
	}

	/**
	 * Creates a plain text e-mail with the subject, the content and the exception of the notification
	 */
	public static function fromNotification(Notification $notification, EmailRecipientInterface $recipient): self
	{
		if ($recipient->getEmail() === '') {
			throw new InvalidArgumentException(sprintf('"%s" needs an email, it cannot be empty.', self::class));
		}

		// The exception is available as a string even without symfony/error-handler
		$parts = array_filter(
			[trim($notification->getContent()), trim($notification->getExceptionAsString())],
			static fn (string $part): bool => $part !== '',
		);

		$mail = (new Message())
			->addTo($recipient->getEmail())
			->setSubject(trim($notification->getEmoji() . ' ' . $notification->getSubject()))
			->setBody($parts !== [] ? implode("\n\n", $parts) : $notification->getSubject());

		return new self($mail, $notification);
	}

	public function getMessage(): Message
	{
		return $this->message;
	}

	public function getNotification(): Notification|null
	{
		return $this->notification;
	}

	public function getRecipientId(): string|null
	{
		$recipients = array_keys((array) $this->message->getHeader('To'));

		return $recipients === [] ? null : implode(', ', $recipients);
	}

	public function getSubject(): string
	{
		return $this->message->getSubject() ?? '';
	}

	public function getOptions(): MessageOptionsInterface|null
	{
		return null;
	}

	/**
	 * @return $this
	 */
	public function transport(string|null $transport): static
	{
		if ($transport !== null) {
			$this->transport = $transport;
		}

		return $this;
	}

	public function getTransport(): string|null
	{
		return $this->transport;
	}

}
