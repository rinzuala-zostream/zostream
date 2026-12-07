<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ChatMessageReadRulesPatchTest extends TestCase
{
    private array $fragment;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2).'/scripts/fix-chat-message-read-rules.php';
        $this->fragment = json_decode(file_get_contents(dirname(__DIR__, 2).'/scripts/chat-message-read-rule.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_patch_preserves_unrelated_access_and_message_write_validation(): void
    {
        $before = ['rules' => ['.read' => false, '.write' => false, 'config' => ['.read' => true],
            'chat_v1' => ['rooms' => ['$roomId' => ['state' => ['.write' => false],
                'messages' => ['.read' => false, '.indexOn' => 'sender_id', '$id' => ['.write' => 'existing write condition']]]]]]];
        $after = \patchChatMessageReadRules($before, $this->fragment);
        $messages = &$after['rules']['chat_v1']['rooms']['$roomId']['messages'];
        $this->assertSame(['sender_id', 'cursor'], $messages['.indexOn']);
        $this->assertStringContainsString('child($roomId)', $messages['.read']);
        $this->assertStringNotContainsString('child($room)', $messages['.read']);
        $this->assertSame($after, \patchChatMessageReadRules($after, $this->fragment));
        // Restoring only the two intended leaves must recover the entire input.
        $messages['.read'] = false;
        $messages['.indexOn'] = 'sender_id';
        $this->assertSame($before, $after);
    }

    public function test_matching_repository_rules_remain_unchanged(): void
    {
        $rules = json_decode(file_get_contents(dirname(__DIR__, 2).'/Library/firebase/database.rules.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($rules, \patchChatMessageReadRules($rules, $this->fragment));
    }

    public function test_ambiguous_room_wildcards_are_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        \patchChatMessageReadRules(['rules' => ['chat_v1' => ['rooms' => ['$a' => [], '$b' => []]]]], $this->fragment);
    }

    public function test_missing_chat_tree_can_be_added_without_changing_other_rules(): void
    {
        $rules = ['rules' => ['.read' => false, 'qr_sessions' => ['$token' => ['.read' => true]]]];
        $patched = \patchChatMessageReadRules($rules, $this->fragment);
        $this->assertSame($rules['rules']['qr_sessions'], $patched['rules']['qr_sessions']);
        $this->assertFalse($patched['rules']['.read']);
        $this->assertSame($this->fragment['.read'], $patched['rules']['chat_v1']['rooms']['$room']['messages']['.read']);
    }
}
