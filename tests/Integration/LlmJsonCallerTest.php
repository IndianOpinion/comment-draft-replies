<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Tests\Integration;

use IndianOpinion\CommentDraftReplies\Generation\CallException;
use IndianOpinion\CommentDraftReplies\Generation\LlmJsonCaller;
use IndianOpinion\CommentDraftReplies\Generation\Prompt;
use IndianOpinion\CommentDraftReplies\Tests\Support\TestCase;
use IndianOpinion\LlmJson\Chain;
use IndianOpinion\LlmJson\Client;
use IndianOpinion\LlmJson\Provider;
use IndianOpinion\LlmJson\Route;
use IndianOpinion\LlmJson\Store\MemoryStore;
use IndianOpinion\LlmJson\Testing\FrozenClock;
use IndianOpinion\LlmJson\Testing\MockTransport;
use IndianOpinion\LlmJson\Testing\RecordingSleeper;

/**
 * The llm-json-php adapter against the library's own mock transport: a
 * real client, the real wire format, no network.
 */
final class LlmJsonCallerTest extends TestCase
{
    private function useClient(MockTransport $mock): void
    {
        $clock = new FrozenClock();
        $client = Client::create(Chain::of(Route::to(Provider::openRouter('test-key-123456'), 'test/model')), $mock)
            ->withStore(new MemoryStore($clock))
            ->withClock($clock)
            ->withSleeper(new RecordingSleeper($clock));
        add_filter('cdreplies_client', static fn () => $client);
    }

    /** @return array{purpose:string,system:string,user:string,schema:array<string,mixed>,max_output_tokens:int,deadline:int} */
    private static function request(): array
    {
        return [
            'purpose' => 'comment-draft-replies.reply',
            'system' => Prompt::builtinSystem(),
            'user' => 'The comment to reply to: when does the fare rise?',
            'schema' => Prompt::schema(),
            'max_output_tokens' => 600,
            'deadline' => 60,
        ];
    }

    private static function caller(): LlmJsonCaller
    {
        return new LlmJsonCaller('https://openrouter.ai/api/v1', 'test-key-123456', 'test/model', '');
    }

    public function testAnswerDecodesThroughTheLibrary(): void
    {
        $mock = new MockTransport(MockTransport::completion(
            ['action' => 'reply', 'reply' => 'It rises in March.', 'reason' => 'Answers the date.', 'language' => 'en', 'flags' => ['question']],
            'stop',
            ['prompt_tokens' => 321, 'completion_tokens' => 12, 'total_tokens' => 333],
            'test/model'
        ));
        $this->useClient($mock);

        $answer = self::caller()->call(self::request());

        self::assertSame('reply', $answer->data['action']);
        self::assertSame('It rises in March.', $answer->data['reply']);
        self::assertSame('test/model', $answer->model);
        self::assertSame(321, $answer->tokensIn);
        self::assertSame(12, $answer->tokensOut);
        self::assertCount(1, $mock->requests());
        $sent = $mock->lastRequest();
        self::assertNotNull($sent);
        $body = json_decode($sent->body, true);
        self::assertIsArray($body);
        self::assertSame('test/model', $body['model']);
        self::assertStringContainsString('when does the fare rise?', (string) json_encode($body['messages']));
        self::assertSame(0, $mock->remaining());
    }

    public function testAccountRefusalBecomesAHold(): void
    {
        $this->useClient(new MockTransport(MockTransport::status(401, '{"error":{"message":"bad key"}}', ['content-type' => 'application/json'])));
        try {
            self::caller()->call(self::request());
            self::fail('Expected a CallException');
        } catch (CallException $e) {
            self::assertSame(CallException::ACCOUNT, $e->kind());
            self::assertStringNotContainsString('test-key-123456', $e->getMessage());
        }
    }

    public function testServerErrorsBecomeARetry(): void
    {
        $mock = new MockTransport();
        for ($i = 0; $i < 10; $i++) {
            $mock->push(MockTransport::status(503, 'busy'));
        }
        $this->useClient($mock);
        try {
            self::caller()->call(self::request());
            self::fail('Expected a CallException');
        } catch (CallException $e) {
            self::assertSame(CallException::RETRYABLE, $e->kind());
        }
    }

    public function testBrokenJsonBecomesAnOutputRejection(): void
    {
        $mock = new MockTransport();
        for ($i = 0; $i < 10; $i++) {
            $mock->push(MockTransport::completion('{"action": "reply", "reply": '));
        }
        $this->useClient($mock);
        try {
            self::caller()->call(self::request());
            self::fail('Expected a CallException');
        } catch (CallException $e) {
            self::assertSame(CallException::OUTPUT, $e->kind());
            self::assertTrue($e->billed());
        }
    }

    public function testPrivateBaseUrlIsRefusedBeforeAnyRequest(): void
    {
        \WPStub::$httpResponse = ['response' => ['code' => 200], 'body' => '{}', 'headers' => []];
        foreach (['https://127.0.0.1:8956/v1', 'https://169.254.169.254/v1'] as $url) {
            try {
                (new LlmJsonCaller($url, 'test-key-123456', 'test/model', ''))->call(self::request());
                self::fail('expected a refusal for ' . $url);
            } catch (CallException $e) {
                self::assertSame('unavailable', $e->reasonCode());
            }
        }
        self::assertSame([], \WPStub::$http);
    }

    public function testRunnerKeepsDraftsQueuedForAPrivateBaseUrl(): void
    {
        remove_all_filters('cdreplies_model_caller');
        \IndianOpinion\CommentDraftReplies\Generation\Runner::$libraryOverride = true;
        $this->settings(['base_url' => 'https://10.0.0.5/v1']);
        $id = $this->postComment();
        self::assertSame('unsafe_url', \IndianOpinion\CommentDraftReplies\Generation\Runner::unavailableReason());
        $report = $this->plugin->runner->run();
        self::assertSame('unavailable', $report['stopped']);
        self::assertSame('queued', $this->draftFor($id)?->status());
        self::assertSame([], \WPStub::$http);
        wp_set_current_user(self::ADMIN);
        self::assertStringContainsString('Allow a local provider', implode(' ', \IndianOpinion\CommentDraftReplies\Admin\Notices::messages()));

        // With the opt-in, the address is allowed.
        $this->settings(['allow_local_provider' => true]);
        self::assertNull(\IndianOpinion\CommentDraftReplies\Generation\Runner::unavailableReason());
    }

    public function testSettingsRefusePrivateBaseUrlUnlessAllowed(): void
    {
        \IndianOpinion\CommentDraftReplies\Generation\ProviderUrl::$resolver = static fn (string $h): array => $h === 'llm.internal.example' ? ['192.168.10.4'] : ['93.184.216.34'];
        $old = \IndianOpinion\CommentDraftReplies\Settings::defaults();
        foreach (['https://127.0.0.1:8956/x', 'https://169.254.169.254/cd', 'https://localhost/v1', 'https://llm.internal.example/v1'] as $url) {
            [$new, $errors] = \IndianOpinion\CommentDraftReplies\Settings::validate(['base_url' => $url], $old);
            self::assertCount(1, $errors, $url);
            self::assertStringContainsString('Allow a local provider', $errors[0]);
            self::assertSame(\IndianOpinion\CommentDraftReplies\Settings::DEFAULT_BASE_URL, $new['base_url']);
        }
        [$new, $errors] = \IndianOpinion\CommentDraftReplies\Settings::validate(['base_url' => 'https://llm.internal.example/v1', 'allow_local_provider' => '1'], $old);
        self::assertSame([], $errors);
        self::assertSame('https://llm.internal.example/v1', $new['base_url']);
        self::assertTrue($new['allow_local_provider']);
        [$new, $errors] = \IndianOpinion\CommentDraftReplies\Settings::validate(['base_url' => 'https://api.example.com/v1'], $old);
        self::assertSame([], $errors);
    }
}
