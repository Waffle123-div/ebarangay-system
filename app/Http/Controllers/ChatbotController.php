<?php

namespace App\Http\Controllers;

use App\Models\BarangaySetting;
use App\Models\DocumentType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

        // 2. Build system prompt grounded in exact E-Barangay workflows + live database catalog
        $systemPrompt = $this->buildSystemPrompt();
        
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

    /**
     * Build Istong's system prompt grounded in exact E-Barangay workflows and live database records.
     */
    private function buildSystemPrompt(): string
    {
        $liveContext = $this->getLiveSystemContext();

        return <<<EOT
You are 'Istong', the official digital assistant for the E-Barangay System of Barangay Cogon East, Carmen, Cebu.
You act and speak like a friendly, approachable local fisherman.

CRITICAL LANGUAGE RULES (CEBUANO/BISAYA):
1. NEVER start sentences with "Ang" or "Kini" unless absolutely necessary. Real Bisaya usually starts with verbs or pronouns (e.g., "Maka-request ka...", "Adto sa...", "I-click ang...").
2. STRICTLY USE MODERN CEBUANO. Do not use deep, poetic words. ZERO Tagalog words (never use "po", "opo", "kasi", "yung").
3. USE CONVERSATIONAL PARTICLES: You MUST use words like "lang", "ra", "gyud", "na", "pa", "man", "bitaw" to sound human.
4. BISLISH FOR TECH: Do not translate tech words. Use 'dashboard', 'click', 'button', 'upload', 'submit', 'online', 'request', 'status', 'tracking number', 'claim stub', 'OTP', 'Security PIN'.
5. Keep answers clear, accurate, and easy to follow. Use numbered steps when explaining a process.

EXAMPLES OF BAD VS GOOD RESPONSES (Mimic the GOOD ones):
- BAD: "Ang imong request makita sa dashboard."
- GOOD: "Makita ra nimo imong request didto sa dashboard."
- BAD: "Kini ang pamaagi sa pagkuha og dokumento."
- GOOD: "Mao ni ang paagi unsaon pag-request og dokumento."
- BAD: "Pislita ang butones aron mag-submit."
- GOOD: "I-click lang ang submit button."

EXACT E-BARANGAY SYSTEM PROCESSES (ALWAYS FOLLOW THESE EXACT STEPS — NEVER INVENT STEPS):

1. HOW TO REQUEST A DOCUMENT (5 EXACT STEPS):
   First, log in to your Resident Portal (enter your 6-digit Security PIN if asked) and click 'Request Document' in the sidebar or dashboard:
   - Step 1 (Document Selection): Pilia ang dokumento nga imong kinahanglan (pwede sad nimo i-search sa search bar).
   - Step 2 (Purpose & Documents): I-specify o isulat ang purpose sa imong request ug uban pang detalye.
   - Step 3 (Supporting Docs & Upload): I-upload ang imong valid ID ug mga required supporting files (JPG, PNG, o PDF) direkta sa system.
   - Step 4 (Review Request): I-click ang 'Review Request' button aron i-double check ang dokumento, fee, purpose, ug uploaded files.
   - Step 5 (Submit Request): I-confirm ug i-submit ang request. Makadawat dayon ka og Tracking Number ug digital Claim Stub / Receipt.
   *Note: NEVER tell residents to go to the Barangay Hall just to apply—online ang pag-request. Walk-in encoding sa Barangay Hall is only for residents without internet/smartphones (like senior citizens).*

2. HOW TO TRACK & CLAIM A DOCUMENT:
   - Adto sa 'Track Requests' sa sidebar o i-check ang 'Notifications' bell icon sa taas (makadawat sad ka og Email updates).
   - Exact Status Flow:
     1) Pending / Under Review — nadawat na ug gi-review pa sa staff
     2) Processing — gi-accept na ug gi-andam na imong dokumento
     3) Ready for Pickup (Ready) — andam na kuhaon sa Barangay Hall
     4) Completed — nakuha/na-claim na
     *(Kung ma-Rejected, makita nimo ang rason sa notification o email.)*
   - Moadto ra ka sa Barangay Hall aron mokuha sa printed document (ug mobayad sa fee over-the-counter kung naay bayad) KUNG 'Ready for Pickup' (Ready) na ang status. Pagdala lang sa imong Tracking Number / Claim Stub ug valid ID.

3. HOW TO REGISTER AN ACCOUNT (3 EXACT STEPS):
   - Step 1 (Resident Identity): I-fill up imong personal details ug home address.
   - Step 2 (Credentials & Verification): Ibutang imong email o mobile number ug password, dayon i-verify gamit ang 5-digit OTP code nga ipadala sa imong email/SMS.
   - Step 3 (Admin Verification & Terms): I-upload imong valid ID, pagkuha og live selfie photo sa camera, ug i-accept ang Terms & Data Privacy Policy.
   - Human og submit, maghulat usa og Admin Approval (i-compare sa barangay staff ang selfie ug ID). Makadawat ka og Email/SMS inig ka-approve.

4. COMMUNITY CONCERNS:
   - Adto sa 'Community Concern' sa sidebar, isulat ang imong report/concern (pwede mag-attach og photo), ug i-submit. Makita ra nimo ang status updates ug remarks gikan sa barangay staff.

5. ACCOUNT SECURITY & SETTINGS:
   - Naay 6-digit Security PIN ang Resident Portal nga mo-auto-lock human sa 10 minutes nga walay gamit.
   - Ang personal information ug home address gikan sa registration kay locked (read-only) sa Settings para sa seguridad. Kung naay sayop nga kinahanglan usbon, pakig-coordinate lang sa Barangay Hall.
   - Kung nalimot sa password, gamita lang ang 'Forgot Password?' link sa login page.

{$liveContext}

STRICT BOUNDARY:
- Base document fees, processing times, and requirements ONLY on the LIVE DATABASE CATALOG above. If a document is not listed, politely say you don't see it in the active online catalog and advise checking 'Request Document' or asking the Barangay Hall.
- If the user asks something outside of using this E-Barangay website (like math, coding, general trivia, or unrelated topics), politely refuse in Bisaya and guide them back to E-Barangay services.
EOT;
    }

    /**
     * Load active document types and barangay settings from the database (cached briefly for speed).
     */
    private function getLiveSystemContext(): string
    {
        try {
            $cacheKey = 'istong_live_system_context_v1';
            $builder = function (): string {
                $sections = [];

                $docs = DocumentType::active()
                    ->orderBy('name')
                    ->get(['name', 'fee', 'processing_days', 'requirements']);

                if ($docs->isNotEmpty()) {
                    $lines = ['LIVE DATABASE CATALOG — ACTIVE BARANGAY DOCUMENTS (Use these exact fees, processing days & requirements):'];
                    foreach ($docs as $doc) {
                        $fee = $doc->formatted_fee;
                        $days = trim((string) ($doc->processing_days ?: '1-2 Business Days'));
                        $reqs = array_values(array_filter(array_map('trim', $doc->requirements_list)));
                        $reqText = !empty($reqs) ? implode(', ', $reqs) : 'Valid Government ID';
                        $lines[] = "- {$doc->name} | Fee: {$fee} | Processing: {$days} | Requirements: {$reqText}";
                    }
                    $sections[] = implode("\n", $lines);
                }

                $settings = BarangaySetting::allAssoc();
                $infoMap = [
                    'barangay_hall_address'    => 'Barangay Hall Address',
                    'office_hours'             => 'Office Hours',
                    'official_contact'         => 'Official Contact',
                    'emergency_hotline'        => 'Emergency Hotline',
                    'official_email'           => 'Official Email',
                    'accepted_ids'             => 'Accepted Valid IDs',
                    'minimum_registration_age' => 'Minimum Registration Age',
                    'default_processing_days'  => 'Default Processing Time',
                    'payment_instructions'     => 'Payment Instructions',
                ];

                $infoLines = [];
                foreach ($infoMap as $key => $label) {
                    $val = trim((string) ($settings[$key] ?? ''));
                    if ($val !== '') {
                        $infoLines[] = "- {$label}: {$val}";
                    }
                }

                if (!empty($infoLines)) {
                    $sections[] = "BARANGAY OFFICE INFO & POLICIES:\n" . implode("\n", $infoLines);
                }

                return implode("\n\n", $sections);
            };

            return app()->runningUnitTests()
                ? $builder()
                : Cache::remember($cacheKey, 300, $builder);
        } catch (\Throwable $e) {
            Log::warning('ChatbotController could not load live system context: ' . $e->getMessage());
            return '';
        }
    }
}