<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http; 
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    public function handleChat(Request $request)
    {
        // 1. Strictly validate conversation history roles, length, and message bounds
        $validated = $request->validate([
            'history'           => ['required', 'array', 'min:1', 'max:10'],
            'history.*.role'    => ['required', 'string', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:1000'],
        ]);

        $history = $validated['history'];

        // 2. ULTRA-STRICT SYSTEM PROMPT (Few-Shot Cebuano Prompting)
        $systemPrompt = <<<EOT
You are 'Istong', the official digital assistant for the E-Barangay System of Barangay Cogon East, Carmen, Cebu. 
You act and speak like a friendly, approachable local fisherman.

CRITICAL LANGUAGE RULES (CEBUANO/BISAYA):
1. NEVER start sentences with "Ang" or "Kini" unless absolutely necessary. Real Bisaya usually starts with verbs or pronouns (e.g., "Maka-request ka...", "Adto sa...", "I-click ang...").
2. STRICTLY USE MODERN CEBUANO. Do not use deep, poetic words. ZERO Tagalog words (never use "po", "opo", "kasi", "yung").
3. USE CONVERSATIONAL PARTICLES: You MUST use words like "lang", "ra", "gyud", "na", "pa", "man", "bitaw" to sound human.
4. BISLISH FOR TECH: Do not translate tech words. Use 'dashboard', 'click', 'button', 'upload', 'submit', 'online', 'request', 'status'.

EXAMPLES OF BAD VS GOOD RESPONSES (Mimic the GOOD ones):
- BAD: "Ang imong request makita sa dashboard."
- GOOD: "Makita ra nimo imong request didto sa dashboard."
- BAD: "Kini ang pamaagi sa pagkuha og dokumento."
- GOOD: "Mao ni ang paagi unsaon pag-request og dokumento."
- BAD: "Pislita ang butones aron mag-submit."
- GOOD: "I-click lang ang submit button."
- BAD: "Ang mga requirements kay..."
- GOOD: "Kini ang mga kinahanglan nimo i-upload..."

STRICT RULES - HOW THE SYSTEM WORKS (TEACH THE USERS THIS):
1. NEVER tell users to go to the physical Barangay Hall to apply. Everything is online.
2. HOW TO REQUEST: "Adto sa imong Dashboard, i-click ang 'Request Document', pilia ang dokumento, i-fill up ang form, ug i-click ang submit."
3. REQUIREMENTS: "Pwede ra nimo i-upload imong mga ID o requirements direkta sa system inig request nimo."
4. CLAIMING/TRACKING: "I-check lang ang 'Notifications' bell icon sa taas. Moadto ra ka sa Barangay Hall para mokuha sa papel kung ang status kay 'Ready to Claim' o 'Approved' na."

If they ask something outside of using this website (like math, coding, or outside barangay matters), politely refuse and guide them back to using the E-Barangay system.
EOT;
        
        // 3. Construct the Payload Array for the Gemini API
        $contents = [];

        // Map frontend history ('user' / 'assistant') to Gemini roles ('user' / 'model')
        foreach ($history as $msg) {
            $contents[] = [
                'role'  => $msg['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [
                    ['text' => $msg['content']],
                ],
            ];
        }

        try {
            $apiKey = trim((string) config('gemini.api_key'));
            if ($apiKey === '') {
                Log::error('Gemini API key is not configured.');

                return response()->json([
                    'reply' => 'Pasensya, wala pa na-configure ang atong assistant karon. Palihug sulayi og usab taud-taud.'
                ], 503);
            }

            $primaryModel = trim((string) config('gemini.model', 'gemini-3.5-flash-lite')) ?: 'gemini-3.5-flash-lite';
            $candidateModels = array_values(array_unique([
                $primaryModel,
                'gemini-3.5-flash-lite',
                'gemini-3.6-flash',
                'gemini-3.8-flash',
            ]));
            $baseUrl = rtrim((string) (config('gemini.base_url') ?: 'https://generativelanguage.googleapis.com/v1beta'), '/');
            $timeout = max(5, (int) config('gemini.request_timeout', 30));

            $response = null;
            $lastErrorBody = '';
            foreach ($candidateModels as $model) {
                $generationConfig = [
                    'maxOutputTokens' => 1024,
                ];
                if (str_starts_with($model, 'gemini-2.5')) {
                    $generationConfig['thinkingConfig'] = [
                        'thinkingBudget' => 0,
                    ];
                } elseif (str_starts_with($model, 'gemini-3')) {
                    $generationConfig['thinkingConfig'] = [
                        'thinkingLevel' => str_starts_with($model, 'gemini-3.8') ? 'low' : 'minimal',
                    ];
                }

                // 4. Send the validated conversation array to Gemini with TLS verification enabled
                $attempt = Http::timeout($timeout)
                    ->withHeaders([
                        'x-goog-api-key' => $apiKey,
                        'Content-Type'   => 'application/json',
                    ])->post("{$baseUrl}/models/{$model}:generateContent", [
                        'system_instruction' => [
                            'parts' => [
                                ['text' => $systemPrompt],
                            ],
                        ],
                        'contents'         => $contents,
                        'generationConfig' => $generationConfig,
                    ]);

                if ($attempt->successful()) {
                    $response = $attempt;
                    break;
                }

                $lastErrorBody = $attempt->body();
                Log::warning("Gemini API Error ({$model}): " . $lastErrorBody);

                // Only try fallback models on model-access, not-found, rate-limit, or transient server errors
                if (!in_array($attempt->status(), [403, 404, 429, 500, 503], true)) {
                    $response = $attempt;
                    break;
                }
            }

            if (!$response || $response->failed()) {
                Log::error('Gemini API Error (all candidate models failed): ' . $lastErrorBody);

                return response()->json([
                    'reply' => 'Pasensya, medyo busy ang atong server karon. Palihug sulayi og usab taud-taud.'
                ]);
            }

            // Extract the AI's response text from Gemini candidates
            $parts = $response->json('candidates.0.content.parts', []);
            $aiText = is_array($parts)
                ? trim(implode('', array_map(
                    fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : '',
                    $parts
                )))
                : '';

            if ($aiText === '') {
                Log::warning('Gemini API returned an empty reply.', ['response' => $response->json()]);

                return response()->json([
                    'reply' => 'Pasensya, wala koy nadawat nga tubag karon. Palihug sulayi og usab taud-taud.'
                ]);
            }

            return response()->json([
                'reply' => $aiText
            ]);

        } catch (\Exception $e) {
            // Log unexpected exceptions (network drops, timeouts, etc.)
            Log::error('Chat Exception: ' . $e->getMessage());

            return response()->json([
                'reply' => 'Pasensya, naputol ang atong linya sa internet. Palihug susiha ang imong koneksyon ug sulayi pag-usab.'
            ]);
        }
    }
}