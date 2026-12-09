<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'e_barangay',
        ]);
    }

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertDontSee('Admin Dashboard');
        $response->assertSee('Sign Up');
        $response->assertSee('Log In');
    }

    public function test_landing_page_does_not_show_admin_dashboard_for_admin_user(): void
    {
        $admin = new User([
            'name' => 'Admin Test User',
            'email' => 'admin_landing_test@example.com',
            'role' => 'admin',
        ]);

        $response = $this->actingAs($admin)->get('/home');

        $response->assertStatus(200);
        $response->assertDontSee('Admin Dashboard');
        $response->assertSee('Sign Up');
        $response->assertSee('Log In');
    }

    public function test_landing_page_shows_resident_dashboard_for_logged_in_resident(): void
    {
        $resident = new User([
            'name' => 'Resident Test User',
            'email' => 'resident_landing_test@example.com',
            'role' => 'resident',
        ]);

        $response = $this->actingAs($resident)->get('/home');

        $response->assertStatus(200);
        $response->assertDontSee('Admin Dashboard');
        $response->assertSee('My Resident Dashboard');
    }

    public function test_landing_page_renders_istong_ai_chat_widget(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Istong AI');
        $response->assertSee('chatWidget');
        $response->assertSee('chatInput');
        $response->assertSee('chatForm');
        $response->assertSee('chatResetBtn');
        $response->assertDontSee('E-Barangay Assistant');
    }

    public function test_chatbot_endpoint_returns_reply(): void
    {
        config([
            'gemini.api_key' => 'test-gemini-key',
            'gemini.model'   => 'gemini-3.8-flash',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role'  => 'model',
                            'parts' => [
                                ['text' => 'Maayong adlaw! Ako si Istong, unsaon nako pagtabang nimo?'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson(route('chatbot.message'), [
            'history' => [
                ['role' => 'user', 'content' => 'Kumusta Istong?'],
                ['role' => 'assistant', 'content' => 'Maayong adlaw!'],
                ['role' => 'user', 'content' => 'Unsaon pag-request og Barangay Clearance?'],
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'reply' => 'Maayong adlaw! Ako si Istong, unsaon nako pagtabang nimo?',
        ]);

        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            return str_contains($request->url(), '/models/gemini-3.8-flash:generateContent')
                && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && ($request['contents'][1]['role'] ?? null) === 'model';
        });
    }

    public function test_chatbot_falls_back_to_flash_lite_if_primary_model_fails(): void
    {
        config([
            'gemini.api_key' => 'test-gemini-key',
            'gemini.model'   => 'gemini-2.5-flash',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*/models/gemini-2.5-flash:generateContent' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Not found']], 404),
            'https://generativelanguage.googleapis.com/*/models/gemini-3.8-flash:generateContent' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Busy']], 503),
            'https://generativelanguage.googleapis.com/*/models/gemini-3.5-flash-lite:generateContent' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role'  => 'model',
                            'parts' => [
                                ['text' => 'Naa ra ko diri, silingan!'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson(route('chatbot.message'), [
            'history' => [
                ['role' => 'user', 'content' => 'mm'],
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJson(['reply' => 'Naa ra ko diri, silingan!']);
    }

    public function test_chatbot_uses_flash_lite_with_minimal_thinking_by_default(): void
    {
        config([
            'gemini.api_key' => 'test-gemini-key',
            'gemini.model'   => 'gemini-3.5-flash-lite',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role'  => 'model',
                            'parts' => [
                                ['text' => 'Maayong adlaw!'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson(route('chatbot.message'), [
            'history' => [
                ['role' => 'user', 'content' => 'Kumusta?'],
            ],
        ]);

        $response->assertStatus(200);
        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            return str_contains($request->url(), '/models/gemini-3.5-flash-lite:generateContent')
                && ($request['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'minimal';
        });
    }

    public function test_chatbot_grounds_system_prompt_in_exact_workflow_and_live_document_catalog(): void
    {
        config([
            'gemini.api_key' => 'test-gemini-key',
            'gemini.model'   => 'gemini-3.5-flash-lite',
        ]);

        $suffix = uniqid();
        $activeName = 'Barangay Residency Test Cert ' . $suffix;
        $disabledName = 'Disabled Hidden Cert ' . $suffix;

        $activeDoc = \App\Models\DocumentType::create([
            'name'            => $activeName,
            'fee'             => 75.00,
            'processing_days' => '1 Business Day',
            'requirements'    => ['Valid Government ID', 'Proof of Billing'],
            'is_active'       => true,
        ]);

        $disabledDoc = \App\Models\DocumentType::create([
            'name'            => $disabledName,
            'fee'             => 999.00,
            'processing_days' => '5 Business Days',
            'requirements'    => ['Hidden Doc'],
            'is_active'       => false,
        ]);

        try {
            \Illuminate\Support\Facades\Http::fake([
                'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                    'candidates' => [
                        [
                            'content' => [
                                'role'  => 'model',
                                'parts' => [
                                    ['text' => 'Mao ni ang 5 ka steps sa pag-request!'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
            ]);

            $response = $this->postJson(route('chatbot.message'), [
                'history' => [
                    ['role' => 'user', 'content' => 'Unsaon pag-request og dokumento ug pila ang bayad?'],
                ],
            ]);

            $response->assertStatus(200);
            \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($activeName, $disabledName) {
                $prompt = (string) ($request['system_instruction']['parts'][0]['text'] ?? '');
                return str_contains($prompt, 'Step 1 (Document Selection)')
                    && str_contains($prompt, 'Step 4 (Review Request)')
                    && str_contains($prompt, 'Step 5 (Submit Request)')
                    && str_contains($prompt, "{$activeName} | Fee: ₱75.00 | Processing: 1 Business Day | Requirements: Valid Government ID, Proof of Billing")
                    && !str_contains($prompt, $disabledName);
            });
        } finally {
            $activeDoc->delete();
            $disabledDoc->delete();
        }
    }

    public function test_registration_page_includes_inline_required_field_indicators_and_hidden_next_buttons(): void
    {
        $response = $this->get(route('resident.register'));

        $response->assertStatus(200);
        $response->assertSee('id="btnNextStep1"', false);
        $response->assertSee('id="btnNextStep2"', false);
        $response->assertSee('This field is required.');
    }

    public function test_landing_page_does_not_contain_news_and_community_concerns_sections(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertDontSee('Barangay News & Announcements');
        $response->assertDontSee('Submit a Community Concern');
        $response->assertDontSee('E-Barangay System Now Live!');
        $response->assertDontSee('Free Barangay Clearance Day');
        $response->assertDontSee('id="news"', false);
        $response->assertDontSee('id="concerns"', false);
        $response->assertDontSee('href="#news"', false);
        $response->assertDontSee('href="#concerns"', false);
    }

    public function test_landing_page_includes_cache_busted_assets_and_stylesheet_fallback(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('css/style.css?v=', false);
        $response->assertSee('js/app.js?v=', false);
        $response->assertSee('mainStylesheet', false);
    }
}

