<?php

namespace App\Controller;

use App\Core\DatabaseLogger;
use App\Service\AppService;
use App\Stashcat\Entities\User as StashcatUser;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use App\Core\NotSentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[IsGranted('ROLE_API')]
class ApiController extends AbstractController
{
    #[Route('/api/send-message', name: 'api_send_message', methods: ['POST'])]
    public function apiSendMessage( KernelInterface $kernel, Request $request, AppService $app , #[CurrentUser] UserInterface $user , #[Autowire(service: 'logger.api')] DatabaseLogger $logger ): Response
    {
        $application = new Application( $kernel );
        $application->setAutoExit(false);

        $content = json_decode( $request->getContent() , true );

        $channel = $request->query->get('channel') ?? $request->request->get('channel') ?? $content['channel'] ?? null;
        $message = $request->query->get('message') ?? $request->request->get('message') ?? $content['message'] ?? null;

        if( !is_string( $message ) || trim( $message ) === '' ){
            return $this->errorResponse('Message missing!' , Response::HTTP_BAD_REQUEST );
        }
        if( !is_string( $channel ) || $channel === '' ){
            return $this->errorResponse('channel missing!' , Response::HTTP_BAD_REQUEST );
        }
        // Nur freigegebene Channels: Unterhaltungen (Platzhalter) gehen per REST nicht, Einzelnachrichten nur über /api/direct-message
        $config = $app->getAppConfig();
        if( !$config->isRestChannelAllowed( $channel ) ){
            return $this->errorResponse('Channel not allowed!' , Response::HTTP_FORBIDDEN );
        }

        // Text wörtlich: Platzhalter wie {%…%} könnten sonst externe Quellen abrufen, der Text kommt von Nutzern des StAN-Managers
        $input = new ArrayInput([
            'command' => 'hermine:send-message',
            '--context' => 'REST',
            '--channel' => $channel,
            '--message' => $message,
            '--literal' => true,
        ]);

        // You can use NullOutput() if you don't need the output
        $output = new BufferedOutput();
        $exitCode = $application->run($input, $output);
        // Ausgabe nur einmal lesen – fetch() leert den Puffer
        $commandOutput = $output->fetch();

        if( $exitCode === Command::SUCCESS ){
            $logger->info(sprintf('Message sent via REST to %s' , $channel ) );
            return new JsonResponse([
                'status' => 'OK',
                'content' => $commandOutput
            ]);
        }

        $logger->emergency(sprintf('Message sent via REST to %s FAILED' , $channel ), ['error' => $commandOutput] );
        // Stacktrace nur ins Log, nicht an den Aufrufer; „posted“ sagt, ob ein neuer Versuch erlaubt ist (postedOf())
        return new JsonResponse([
            'status' => 'ERROR',
            'content' => trim( preg_replace( '/\n\s*Exception trace:.*$/s' , '' , $commandOutput ) ?? $commandOutput ),
            'posted' => self::postedOf( $exitCode ),
        ], Response::HTTP_INTERNAL_SERVER_ERROR );
    }

    /**
     * Ob bei einem Fehler etwas gepostet wurde: „no“ = sicher nicht (vor dem Senden gescheitert oder von Hermine abgelehnt, neuer
     * Versuch erlaubt), „unknown“ = kann schon im Channel stehen (kein neuer Versuch). Feld seit 4.4.0, nur bei 500.
     */
    public static function postedOf( int $exitCode ): string
    {
        return $exitCode === NotSentException::EXIT_CODE ? 'no' : 'unknown';
    }

    /**
     * Channels, die der StAN-Manager nutzen darf (nur lesend): vorerst nur die feste Liste allowed_channel, ohne den
     * Unterhaltungs-Platzhalter. Ohne Anmeldung bei Hermine. Antwort: status, channels (Namen).
     */
    #[Route('/api/channels', name: 'api_channels', methods: ['POST'])]
    public function apiChannels( AppService $app , #[Autowire(service: 'logger.api')] DatabaseLogger $logger ): Response
    {
        $config = $app->getAppConfig();
        $placeholder = $config->getConversationChannelPlaceholderName();
        $channels = array_values( array_unique( array_filter( array_map( 'strval' , $config->getAllowedChannelNames() ) , fn( string $name ) => $name !== '' && $name !== $placeholder ) ) );

        $logger->info( sprintf('Channel list sent via REST (%d)' , count( $channels ) ) );
        return new JsonResponse([
            'status' => 'OK',
            'channels' => $channels
        ]);
    }

    /**
     * Mitglieder eines Channels (nur lesend) – z. B. für Abfragen im StAN-Manager. Nur Channels aus allowed_channel,
     * nicht der Unterhaltungs-Platzhalter. Antwort: status, channel (id, name), ownUserId (der Account des Bots), members.
     */
    #[Route('/api/channel-members', name: 'api_channel_members', methods: ['POST'])]
    public function apiChannelMembers( Request $request , AppService $app , #[Autowire(service: 'logger.api')] DatabaseLogger $logger ): Response
    {
        $content = json_decode( $request->getContent() , true );
        $channelName = is_array( $content ) && is_string( $content['channel'] ?? null ) ? trim( $content['channel'] ) : '';
        if( $channelName === '' ){
            return $this->errorResponse('channel missing!' , Response::HTTP_BAD_REQUEST );
        }
        $config = $app->getAppConfig();
        if( !$config->isRestChannelAllowed( $channelName ) ){
            return $this->errorResponse('Channel not allowed!' , Response::HTTP_FORBIDDEN );
        }

        try {
            $mediator = $app->getMediator();
            if( !$mediator->login() ){
                throw new \Exception('Login failed!');
            }
            $mediator->loadCompanies();
            $company = $mediator->requireCompany( $config->getStashcatEventCompany() );
            $mediator->loadChannelSubscripted( $company );
            if( ( $channel = $mediator->getChannelOfCompany( $channelName , $company ) ) === null ){
                return $this->errorResponse('Channel not found!' , Response::HTTP_NOT_FOUND );
            }
            $members = array_values( array_map( [ self::class , 'memberData' ] , $mediator->getChannelMembers( $channel ) ) );
        } catch( \Throwable $e ){
            $logger->error( sprintf('Loading channel members via REST failed (%s)' , $channelName ) , [ 'error' => $e->getMessage() ] );
            return $this->errorResponse('Loading channel members failed!' , Response::HTTP_INTERNAL_SERVER_ERROR );
        }

        $logger->info( sprintf('Channel members sent via REST (%s, %d)' , $channelName , count( $members ) ) );
        return new JsonResponse([
            'status' => 'OK',
            'channel' => [ 'id' => strval( $channel->getId() ) , 'name' => $channelName ],
            'ownUserId' => $mediator->getOwnUserId(),
            'members' => $members
        ]);
    }

    /**
     * Persönliche Nachricht (z. B. PIN für die Dienst-Abfragen des StAN-Managers) in die 1:1-Unterhaltung mit einem
     * Mitglied eines freigegebenen Channels. Nie an den eigenen Account. Gibt es noch keine Unterhaltung, wird nur mit
     * "createConversation": true eine angelegt (StashcatMediator::createConversation(), noch nicht mit Hermine erprobt),
     * sonst 404. Der Text kommt nicht ins Log (kann eine PIN enthalten). Antwort: status, conversationId, created.
     */
    #[Route('/api/direct-message', name: 'api_direct_message', methods: ['POST'])]
    public function apiDirectMessage( Request $request , AppService $app , #[Autowire(service: 'logger.api')] DatabaseLogger $logger ): Response
    {
        $content = json_decode( $request->getContent() , true );
        $content = is_array( $content ) ? $content : [];
        $userId = trim( strval( $content['userId'] ?? '' ) );
        $channelName = is_string( $content['channel'] ?? null ) ? trim( $content['channel'] ) : '';
        $message = trim( strval( $content['message'] ?? '' ) );
        // Only on explicit request: without an existing 1:1 conversation a new one is created (not yet tried against Hermine)
        $createConversation = ( $content['createConversation'] ?? false ) === true;
        if( $userId === '' || $channelName === '' || $message === '' ){
            return $this->errorResponse('userId, channel or message missing!' , Response::HTTP_BAD_REQUEST );
        }
        $config = $app->getAppConfig();
        if( !$config->isRestChannelAllowed( $channelName ) ){
            return $this->errorResponse('Channel not allowed!' , Response::HTTP_FORBIDDEN );
        }

        // Bis zum Senden scheitert nichts, was schon gepostet hat: „posted: no“, danach „unknown“ (postedOf())
        $sending = false;
        try {
            $mediator = $app->getMediator();
            if( !$mediator->login() ){
                throw new \Exception('Login failed!');
            }
            if( $userId === $mediator->getOwnUserId() ){
                return $this->errorResponse('Not to the own account!' , Response::HTTP_FORBIDDEN );
            }
            $mediator->decryptPrivateKey();
            $mediator->loadCompanies();
            $company = $mediator->requireCompany( $config->getStashcatEventCompany() );
            $mediator->loadChannelSubscripted( $company );
            if( ( $channel = $mediator->getChannelOfCompany( $channelName , $company ) ) === null ){
                return $this->errorResponse('Channel not found!' , Response::HTTP_NOT_FOUND );
            }
            $memberIds = array_map( fn( StashcatUser $member ) => strval( $member->getId() ) , $mediator->getChannelMembers( $channel ) );
            if( !in_array( $userId , $memberIds , true ) ){
                return $this->errorResponse('User is not a member of the channel!' , Response::HTTP_FORBIDDEN );
            }
            $created = false;
            if( ( $conversation = $mediator->findDirectConversation( $userId ) ) === null ){
                if( !$createConversation ){
                    return $this->errorResponse('No conversation with this user yet – please start one by hand once or allow creating one.' , Response::HTTP_NOT_FOUND );
                }
                try {
                    $conversation = $mediator->createConversation( [ $userId ] );
                    $created = true;
                } catch( \Throwable $e ){
                    // The reason helps with the first attempts (e.g. keys that cannot be verified) – it contains no message text
                    $logger->error( sprintf('Creating a conversation via REST failed (user %s)' , $userId ) , [ 'error' => $e->getMessage() ] );
                    return $this->errorResponse( 'Creating the conversation failed: ' . $e->getMessage() , Response::HTTP_BAD_GATEWAY , 'no' );
                }
                $logger->info( sprintf('Conversation created via REST (user %s, conversation %s)' , $userId , $conversation->getId() ) );
            }
            if( !$created ){
                $mediator->decryptConversationPrivateKey( $conversation );
            }
            $sending = true;
            $result = $mediator->sendMessageToConversation( $message . $config->getAutoAppendToMessages() , $conversation );
            $sending = false;
            if( $result->_getStatusValue() != 'OK' ){
                throw new \Exception( sprintf('Sending message failed, status: %s' , $result->_getStatusValue() ) );
            }
        } catch( \Throwable $e ){
            $logger->error( sprintf('Direct message via REST failed (user %s)' , $userId ) , [ 'error' => $e->getMessage() ] );
            return $this->errorResponse('Sending the direct message failed!' , Response::HTTP_INTERNAL_SERVER_ERROR , $sending ? 'unknown' : 'no' );
        }

        $logger->info( sprintf('Direct message sent via REST (user %s, conversation %s)' , $userId , $conversation->getId() ) );
        return new JsonResponse([
            'status' => 'OK',
            'conversationId' => strval( $conversation->getId() ),
            'created' => $created
        ]);
    }

    /**
     * @return array{id: string, first_name: string, last_name: string, department: string|null, display_name: string}
     */
    public static function memberData( StashcatUser $user ): array
    {
        return [ 'id' => strval( $user->getId() ) ] + $user->getNameParts() + [ 'display_name' => $user->getDisplayName() ];
    }

    /**
     * @param string $message
     * @param int $statusCode
     * @return JsonResponse
     */
    protected function errorResponse( string $message , int $statusCode , ?string $posted = null ): JsonResponse
    {
        return new JsonResponse([
            'status' => 'ERROR',
            'message' => $message
        ] + ( $posted === null ? [] : [ 'posted' => $posted ] ), $statusCode );
    }


}