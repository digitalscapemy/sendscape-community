<?php

namespace Tests\Fakes;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** A Symfony mailer transport that records what it was asked to send. */
class RecordingSymfonyTransport implements TransportInterface
{
    /** @var list<array{message: string, sender: string, recipients: list<string>}> */
    public array $sent = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->sent[] = [
            'message' => $message->toString(),
            'sender' => $envelope?->getSender()->getAddress() ?? '',
            'recipients' => array_map(fn ($a) => $a->getAddress(), $envelope?->getRecipients() ?? []),
        ];

        return null;
    }

    public function __toString(): string
    {
        return 'recording://';
    }

    /** @return array{message: string, sender: string, recipients: list<string>} */
    public function last(): array
    {
        return $this->sent[array_key_last($this->sent)];
    }
}
