<?php declare(strict_types = 1);

namespace Contributte\Notifier\Mail;

use Nette\Mail\Mailer;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\TransportInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Notifier transport sending e-mail messages by a Nette mailer
 */
final class MailTransport implements TransportInterface
{

	public function __construct(
		private readonly Mailer $mailer,
		private readonly EventDispatcherInterface|null $dispatcher = null,
	)
	{
	}

	public function send(MessageInterface $message): SentMessage
	{
		if (!$message instanceof MailMessage) {
			throw new LogicException(sprintf('The "%s" transport only supports instances of "%s" (instance of "%s" given).', $this, MailMessage::class, $message::class));
		}

		$transport = $message->getTransport();
		if ($transport !== null && $transport !== (string) $this) {
			throw new InvalidArgumentException(sprintf('The "%s" transport does not exist (available transports: "%s").', $transport, $this));
		}

		$this->dispatcher?->dispatch(new MessageEvent($message));

		try {
			$this->mailer->send($message->getMessage());
		} catch (Throwable $error) {
			$this->dispatcher?->dispatch(new FailedMessageEvent($message, $error));

			throw $error;
		}

		$sentMessage = new SentMessage($message, (string) $this);
		$this->dispatcher?->dispatch(new SentMessageEvent($sentMessage));

		return $sentMessage;
	}

	public function supports(MessageInterface $message): bool
	{
		return $message instanceof MailMessage && in_array($message->getTransport(), [null, (string) $this], true);
	}

	public function __toString(): string
	{
		return 'nette-mail';
	}

}
