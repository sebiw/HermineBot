<?php

namespace App\Core;

/**
 * Sicher nicht gepostet: vor dem Senden gescheitert (Anmeldung, Channel, Schlüssel, Platzhalter) oder von Hermine abgelehnt.
 * Beendet hermine:send-message mit EXIT_CODE; /api/send-message meldet dann „posted: no“, und der StAN-Manager darf es erneut
 * versuchen. Jeder andere Fehler kann nach dem Senden entstanden sein („posted: unknown“, kein neuer Versuch; offene Frage 3B im
 * StAN-Manager, entschieden 2026-12-07).
 */
class NotSentException extends \RuntimeException
{
    public const EXIT_CODE = 3;

    public function __construct( string $message , ?\Throwable $previous = null )
    {
        parent::__construct( $message , self::EXIT_CODE , $previous );
    }

    public static function wrap( \Throwable $exception ): self
    {
        return $exception instanceof self ? $exception : new self( $exception->getMessage() , $exception );
    }
}
