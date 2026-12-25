<?php

namespace App\Library\Assistant\Modules;

final class ConversationsTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'conversations';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\UnansweredConversationsTool::class,
            \App\Library\Assistant\Tools\WaitingMessageTool::class,
            \App\Library\Assistant\Tools\Conversations\SearchConversationsTool::class,
            \App\Library\Assistant\Tools\Conversations\ConversationThreadTool::class,
            \App\Library\Assistant\Tools\Conversations\SnippetsTool::class,
            \App\Library\Assistant\Tools\Conversations\EmailThreadsTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Conversations\SetConversationStateTool::class,
            \App\Library\Assistant\Tools\DraftReplyTool::class,
            \App\Library\Assistant\Tools\Conversations\SendReplyTool::class,
            \App\Library\Assistant\Tools\Conversations\SendEmailTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['message', 'messages', 'conversation', 'reply', 'replied', 'text', 'sms', 'follow up', 'follow-up', 'snippet', 'inbox', 'email', 'mail', 'send', 'waiting', 'unanswered', 'summar'];
    }
}
