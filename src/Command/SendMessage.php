<?php

// src/Command/CreateUserCommand.php
namespace App\Command;

use App\Core\Config;
use App\Core\DatabaseLogger;
use App\Core\MessageDecorator;
use App\Core\NotSentException;
use App\Kernel;
use App\Service\AppService;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// the name of the command is what users type after "php bin/console"
#[AsCommand(name: 'hermine:send-message', description: 'Send on Message to a Hermine-Channel')]
class SendMessage extends Command
{

    private ManagerRegistry $doctrine;
    private DatabaseLogger $logger;
    private Kernel $kernel;
    private AppService $appService;

    /**
     * @param AppService $app
     * @param ManagerRegistry $doctrine
     * @param DatabaseLogger $logger
     * @param Kernel $kernel
     * @param string|null $name
     */
    public function __construct(  AppService $app , ManagerRegistry $doctrine , #[Autowire(service: 'logger.events')] DatabaseLogger $logger , Kernel $kernel , ?string $name = null)
    {
        $this->doctrine = $doctrine;
        $this->logger = $logger;
        $this->kernel = $kernel;
        $this->appService = $app;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('context' , '-x' , InputOption::VALUE_OPTIONAL , 'Context of this Call' , 'Console' );
        $this->addOption('channel' , '-c' , InputOption::VALUE_REQUIRED , 'Target-Channel' , $this->getAppService()->getAppConfig()->getConversationChannelPlaceholderName() );
        $this->addOption('conversationId' , null , InputOption::VALUE_REQUIRED , 'Target-Conversation ID' , null );
        $this->addOption('message' , '-m' , InputOption::VALUE_REQUIRED , 'Message to send' );
        $this->addOption('message-b64' , '-b' , InputOption::VALUE_REQUIRED , 'Message to send as Base64 encoded string' );
        $this->addOption('literal' , null , InputOption::VALUE_NONE , 'Send the text as is, without replacing placeholders' );
    }

    /**
     * @return AppService
     */
    protected function getAppService(): AppService
    {
        return $this->appService;
    }

    /**
     * @return ManagerRegistry
     */
    protected function getDoctrine(): ManagerRegistry
    {
        return $this->doctrine;
    }

    /**
     * @return DatabaseLogger
     */
    protected function getLogger(): DatabaseLogger
    {
        return $this->logger;
    }

    /**
     * @return Kernel
     */
    protected function getKernel(): Kernel
    {
        return $this->kernel;
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output ): int
    {

        $context = $input->getOption('context');
        if( empty( $context ) ){
            $context = 'Console';
        }

        $conversationId = $conversation = null;

        // Alles bis zum Senden: scheitert es, ist sicher nichts gepostet (NotSentException, „posted: no“ an /api/send-message)
        try {

        $channelTarget = trim( $input->getOption('channel') );
        if( empty( $channelTarget ) || !in_array( $channelTarget , $this->getAppService()->getAppConfig()->getAllowedChannelNames() ) ){
            throw new \Exception('Invalid Channel-Target: ' . $channelTarget );
        }

        // Remove channel target if its a conversation
        if( $channelTarget === $this->getAppService()->getAppConfig()->getConversationChannelPlaceholderName() ){
            $channelTarget = null;
            if( ( $conversationId = $input->getOption('conversationId' ) ) === null ){
                throw new \Exception('Conversation ID Missing!' );
            }
        }

        foreach( [ 'message' => null , 'message-b64' => 'base64_decode' ] AS $key => $callback ){
            $eventText =  trim( $input->getOption( $key ) ?? '' );
            if( $eventText !== '' ){
                if( $callback !== null ){
                    $eventText = $callback( $eventText );
                }
                break;
            }
        }

        if( empty( $eventText ) ){
            throw new \Exception('Sending empty Messages is not allowed!');
        }

        $this->getLogger()->log(LogLevel::DEBUG , sprintf('%s: Started event handler' , $context ) );

        $jsonResult = [];

        $stashcatMediator = $this->getAppService()->getMediator();
        if( !$stashcatMediator->login() ){
            throw new \RuntimeException('Hermine rejected the login');
        }
        $stashcatMediator->decryptPrivateKey();
        $stashcatMediator->loadCompanies();

        $THWCompany = $stashcatMediator->requireCompany( $this->getAppService()->getAppConfig()->getStashcatEventCompany() );

        if( $channelTarget !== null ){

            $stashcatMediator->loadChannelSubscripted( $THWCompany );

            $THWChannel = $stashcatMediator->getChannelOfCompany( $channelTarget , $THWCompany )
                ?? throw new \RuntimeException( sprintf( 'Channel %s not found in Hermine' , $channelTarget ) );
            $stashcatMediator->decryptChannelPrivateKey( $THWChannel );

            // Prepare Message...
            // Decorator....
            $messageDecorator = new MessageDecorator( $this->getKernel()->getContainer() , [
                $THWCompany,
                $THWChannel,
                $this->getAppService()
            ]);

        } elseif( $conversationId !== null ){

            $stashcatMediator->loadConversations();

            if( ( $conversation = $stashcatMediator->getConversationById( $conversationId ) ) === null ){
                throw new \Exception(sprintf("Conversation not found by ID #%s " , $conversationId ) );
            }

            $stashcatMediator->decryptConversationPrivateKey( $conversation );

            // Prepare Message...
            // Decorator....
            $messageDecorator = new MessageDecorator( $this->getKernel()->getContainer() , [
                $THWCompany,
                $this->getAppService()
            ]);

        } else {
            throw new \Exception('Argument missing!');
        }

        if( !$input->getOption('literal') ){
            $eventText = $messageDecorator->replace( $eventText );
        }
        } catch( \Throwable $exception ){
            throw NotSentException::wrap( $exception );
        }

        // Send message!
        if( $channelTarget !== null ){
            $result = $stashcatMediator->sendMessageToChannel( $eventText . $this->getAppService()->getAppConfig()->getAutoAppendToMessages() , $THWChannel );

            if( $result->_getStatusValue() == 'OK' ){
                $this->getLogger()->log(LogLevel::INFO , sprintf('Message sent to channel %s' , $channelTarget  ) , [ 'text' => $eventText ]);
            }

        } else {

            $memberNames = [];
            foreach( $conversation->getMembers() AS $member ){
                $memberNames[] = $member->getCompleteName();
            }

            $result = $stashcatMediator->sendMessageToConversation( $eventText . $this->getAppService()->getAppConfig()->getAutoAppendToMessages() , $conversation );

            if( $result->_getStatusValue() == 'OK' ){
                $this->getLogger()->log(LogLevel::INFO , sprintf('Message sent to conversation %s, members: %s' , $conversation->getId() , implode(', ' , $memberNames ) ) , [ 'text' => $eventText ]);
            }

        }

        // Nicht angenommen -> Fehler melden, statt Erfolg vorzutäuschen (Wiederholen ist Sache des Aufrufers)
        // Hermine hat abgelehnt: nicht gepostet, ein neuer Versuch ist erlaubt
        if( $result->_getStatusValue() != 'OK' ){
            throw new NotSentException(sprintf('Sending message failed, status: %s' , $result->_getStatusValue() ));
        }

        $jsonResult['status'] = 'OK';
        $jsonResult['events'] = [
            'processed' => 1,
            'details' => [
                'channelTarget' => $channelTarget,
                'eventText' => $eventText
            ]
        ];

        $output->writeln( json_encode( $jsonResult , JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR ) );
        return Command::SUCCESS;
    }

}