<?php

namespace Tests\Feature\Assistant;

use App\Models\HistoricalArticle;
use App\Models\User;
use App\Services\Assistant\AssistantServiceUnavailable;
use App\Services\Assistant\ChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroqFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const OPENAI = 'https://api.openai.com/*';

    private const GROQ = 'https://api.groq.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'assistant.enabled' => true,
            'assistant.provider' => 'openai',
            'assistant.openai.api_key' => 'openai-secret',
            'assistant.groq.api_key' => 'groq-secret',
            'assistant.groq.models' => ['openai/gpt-oss-120b', 'qwen/qwen3.8-27b'],
        ]);

        HistoricalArticle::create([
            'title' => 'Sejarah Gapura Lama',
            'slug' => 'sejarah-gapura-lama',
            'summary' => 'Gapura lama dibangun pada tahun 1920.',
            'content' => 'Sumber sejarah gapura.',
            'category' => 'Sejarah',
            'is_published' => true,
            'is_featured' => false,
        ]);
    }

    public function test_groq_is_not_called_when_openai_succeeds(): void
    {
        Http::fake([
            self::OPENAI => Http::response(['output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => 'Jawaban OpenAI [1].']],
            ]]]),
            self::GROQ => $this->groqAnswer('Jawaban Groq [1].'),
        ]);

        $this->assertSame('Jawaban OpenAI [1].', $this->ask());
        Http::assertSentCount(1);
    }

    public function test_gpt_oss_answers_first_when_openai_fails(): void
    {
        Http::fake([
            self::OPENAI => Http::response([], 429),
            self::GROQ => $this->groqAnswer('Jawaban Groq [1].'),
        ]);

        $this->assertSame('Jawaban Groq [1].', $this->ask());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.groq.com/openai/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer groq-secret')
            && $request['model'] === 'openai/gpt-oss-120b'
            && $request['reasoning_effort'] === 'low'
            && $request['include_reasoning'] === false);
    }

    public function test_qwen_answers_when_openai_and_gpt_oss_fail(): void
    {
        Http::fake([
            self::OPENAI => Http::response([], 500),
            self::GROQ => Http::sequence()
                ->push([], 429)
                ->push(['choices' => [['message' => ['content' => 'Jawaban Qwen [1].']]]]),
        ]);

        $this->assertSame('Jawaban Qwen [1].', $this->ask());
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request['model'] === 'qwen/qwen3.8-27b'
            && $request['reasoning_effort'] === 'none'
            && ! isset($request['include_reasoning']));
    }

    public function test_gpt_oss_citation_styles_keep_their_sources(): void
    {
        foreach (['【1】', '【1†L1-L3】', '[1†source]', '[1]'] as $citation) {
            Http::swap(new Factory());
            Http::fake([
                self::OPENAI => Http::response([], 500),
                self::GROQ => $this->groqAnswer("Dibangun tahun 1920 {$citation}."),
            ]);

            $reply = $this->reply();

            $this->assertSame('Dibangun tahun 1920 [1].', $reply['answer']);
            $this->assertCount(1, $reply['sources']);
        }
    }

    public function test_the_original_error_is_kept_when_every_model_fails(): void
    {
        Http::fake([
            self::OPENAI => Http::response([], 500),
            self::GROQ => Http::response(['error' => ['message' => 'private provider detail']], 429),
        ]);

        try {
            $this->ask();
            $this->fail('All providers failing must fail closed.');
        } catch (AssistantServiceUnavailable $exception) {
            $this->assertSame('Layanan OpenAI sedang tidak tersedia. Coba lagi sebentar.', $exception->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_the_fallback_is_disabled_without_a_groq_key(): void
    {
        config(['assistant.groq.api_key' => null]);
        Http::fake([
            self::OPENAI => Http::response([], 500),
            self::GROQ => $this->groqAnswer('Jawaban Groq [1].'),
        ]);

        try {
            $this->ask();
            $this->fail('The provider error must be returned when no fallback is configured.');
        } catch (AssistantServiceUnavailable) {
            Http::assertSentCount(1);
        }
    }

    private function ask(): string
    {
        return $this->reply()['answer'];
    }

    private function reply(): array
    {
        return app(ChatService::class)
            ->reply('Ringkas artikel sejarah yang tersedia', 'internal', new User(['role' => 'super_admin']));
    }

    private function groqAnswer(string $content)
    {
        return Http::response(['choices' => [['message' => ['content' => $content]]]]);
    }
}
