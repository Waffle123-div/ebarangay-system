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
        
        // 3. Construct the Payload Array for the Groq API
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt]
        ];

        // Loop through the history sent from the frontend and append it to our $messages array
        foreach ($history as $msg) {
            $messages[] = [
                'role' => $msg['role'],      // This will be either 'user' or 'assistant'
                'content' => $msg['content']  // The actual text of the message
            ];
        }

        try {
            $apiKey = (string) config('services.groq.api_key');
            if ($apiKey === '') {
                Log::error('Groq API key is not configured.');

                return response()->json([
                    'reply' => 'Pasensya, wala pa na-configure ang atong assistant karon. Palihug sulayi og usab taud-taud.'
                ], 503);
            }

            // 4. Send the validated conversation array to the AI with TLS verification enabled
            $response = Http::timeout(15)
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ])->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => 'openai/gpt-oss-20b',
                    'messages' => $messages,
                    'max_tokens' => 512,
                ]);

            if ($response->failed()) {
                Log::error('Groq API Error: ' . $response->body());

                return response()->json([
                    'reply' => 'Pasensya, medyo busy ang atong server karon. Palihug sulayi og usab taud-taud.'
                ]);
            }

            // Extract the AI's response text
            $aiText = $response->json('choices.0.message.content');
            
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