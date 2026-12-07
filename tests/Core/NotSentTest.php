<?php

namespace App\Tests\Core;

use App\Controller\ApiController;
use App\Core\NotSentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Offene Frage 3B im StAN-Manager (entschieden 2026-12-07): Ein Fehler beim Senden heißt nicht „nicht gepostet“. /api/send-message
 * und /api/direct-message sagen deshalb bei 500 mit „posted“, ob sicher nichts rausging („no“: vor dem Senden gescheitert oder von
 * Hermine abgelehnt) oder ob es offen ist („unknown“); nur bei „no“ versucht der StAN-Manager es erneut.
 */
class NotSentTest extends TestCase
{
    public function testNotSentEndsTheCommandWithItsOwnExitCode(): void
    {
        $this->assertSame( NotSentException::EXIT_CODE , $this->runFailing( new NotSentException( 'Hermine rejected the login' ) ) );
        $this->assertSame( 'no' , ApiController::postedOf( NotSentException::EXIT_CODE ) );
    }

    public function testAnyOtherFailureIsUnknown(): void
    {
        $exitCode = $this->runFailing( new \RuntimeException( 'Zeitüberschreitung beim Senden' ) );
        $this->assertNotSame( NotSentException::EXIT_CODE , $exitCode );
        $this->assertSame( 'unknown' , ApiController::postedOf( $exitCode ) );
    }

    public function testWrapKeepsTheMessage(): void
    {
        $wrapped = NotSentException::wrap( new \RuntimeException( 'Channel Beispiel not found in Hermine' ) );
        $this->assertSame( 'Channel Beispiel not found in Hermine' , $wrapped->getMessage() );
        $this->assertSame( NotSentException::EXIT_CODE , $wrapped->getCode() );
        $this->assertSame( $wrapped , NotSentException::wrap( $wrapped ) );
    }

    /** wie ApiController: Befehl über die Konsole, Ausnahmen abgefangen */
    private function runFailing( \Throwable $failure ): int
    {
        $application = new Application();
        $application->setAutoExit( false );
        $application->addCommand( new class( $failure ) extends Command {
            public function __construct( private readonly \Throwable $failure )
            {
                parent::__construct( 'test:fail' );
            }

            protected function execute( InputInterface $input , OutputInterface $output ): int
            {
                throw $this->failure;
            }
        } );
        return $application->run( new ArrayInput( [ 'command' => 'test:fail' ] ) , new BufferedOutput() );
    }
}
