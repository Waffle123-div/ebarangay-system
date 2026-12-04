<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Mail\ResetPasswordCodeMail;
use App\Mail\PasswordChangedMail;
use App\Mail\RegistrationOtpMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use App\Services\StoredFileService;

class ResidentAuthController extends Controller
{
    public function showLoginForm()
    {
        if (Auth::check()) {
            if (trim(strtolower(Auth::user()->role)) === 'admin') {
                return redirect()->route('admin.dashboard');
            }
            return $this->smartRedirect(Auth::user());
        }
        return view('resident.auth.login');
    }

    public function login(Request $request)
    {
        $rules = [
            'email' => ['required'], // Can be email or phone number now
            'password' => ['required'],
        ];

        if (filled(config('services.recaptcha.secret_key'))) {
            $rules['g-recaptcha-response'] = ['required', function ($attribute, $value, $fail) {
                if (! $this->verifyRecaptchaToken($value)) {
                    $fail('Please complete the reCAPTCHA verification.');
                }
            }];
        }

        $request->validate($rules, [
            'g-recaptcha-response.required' => 'Please complete the reCAPTCHA verification.',
        ]);

        $loginInput = $request->input('email'); 

        // Determine if input is an email or a phone number
        $field = filter_var($loginInput, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone_number';

        // If it's a phone number, clean it up just like we did during registration
        if ($field === 'phone_number') {
            $loginInput = preg_replace('/[^0-9]/', '', $loginInput);
        }

        // Block administrator accounts before authenticating into the resident portal
        $candidate = User::where($field, $loginInput)->first();
        if ($candidate && trim(strtolower((string) $candidate->role)) === 'admin') {
            $errorMsg = Hash::check($request->password, (string) $candidate->password)
                ? 'Administrator accounts must sign in via the Admin Portal.'
                : 'The provided credentials do not match our records.';

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $errorMsg,
                ], 422);
            }

            return back()->withErrors([
                'email' => $errorMsg,
            ])->onlyInput('email');
        }

        // Attempt authentication using the resolved column name
        if (Auth::attempt([$field => $loginInput, 'password' => $request->password])) {
            $user = Auth::user();

            // Defense-in-depth: never allow an administrator session from the resident login endpoint
            if (trim(strtolower((string) $user->role)) === 'admin') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                $errorMsg = 'Administrator accounts must sign in via the Admin Portal.';
                if ($request->expectsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $errorMsg,
                    ], 403);
                }

                return back()->withErrors([
                    'email' => $errorMsg,
                ])->onlyInput('email');
            }

            $request->session()->regenerate();
            $this->rememberIntendedUrl($request->input('intended'));

            if ($request->expectsJson()) {
                return $this->smartRedirectJson($user);
            }

            return $this->smartRedirect($user);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'The provided credentials do not match our records.',
            ], 422);
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    // ==========================================
    // FORGOT PASSWORD (UPDATED FOR SMS)
    // ==========================================
    
    public function showForgotPasswordForm()
    {
        return view('resident.auth.forgot_password');
    }

    public function searchAccount(Request $request)
    {
        $rules = [
            'login_id' => ['required'],
        ];

        if (!app()->environment(['local', 'testing']) && filled(config('services.recaptcha.secret_key'))) {
            $rules['g-recaptcha-response'] = ['required', function ($attribute, $value, $fail) {
                if (! $this->verifyRecaptchaToken($value)) {
                    $fail('Please complete the CAPTCHA to prove you are a human.');
                }
            }];
        }

        $request->validate($rules);

        $loginInput = $request->input('login_id');
        $field = filter_var($loginInput, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone_number';

        if ($field === 'phone_number') {
            $loginInput = preg_replace('/[^0-9]/', '', $loginInput);
        }

        $user = User::where($field, $loginInput)->first();

        if (!$user) {
            return back()->withErrors(['login_id' => 'We could not find an account matching that information. Please try again.'])->withInput();
        }

        if (trim(strtolower($user->status)) !== 'active') {
            return back()->withErrors(['login_id' => 'Your account has not been approved by the admin yet. Password recovery is only available for fully active accounts.'])->withInput();
        }

        return view('resident.auth.forgot_password_confirm', compact('user'))->with('identifier', $loginInput);
    }

    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => 'required|string|max:255']); 
        
        $identifier = trim((string) $request->input('email'));
        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone_number';
        if ($field === 'phone_number') {
            $identifier = preg_replace('/[^0-9]/', '', $identifier);
        }

        $user = User::where($field, $identifier)->first();

        if (!$user || trim(strtolower((string) $user->role)) === 'admin' || trim(strtolower((string) $user->status)) !== 'active') {
            return redirect()->route('resident.forgot_password')->withErrors(['login_id' => 'Invalid recovery request.']);
        }

        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $identifier],
            ['token' => Hash::make($code), 'created_at' => now()]
        );

        session([
            'reset_email' => $identifier,
            'reset_code_attempts' => 0,
        ]);

        if ($field === 'email') {
            Mail::to($identifier)->send(new ResetPasswordCodeMail($code, $user->name));
        } else {
            $message = "E-Barangay: {$code} is your password reset code. Please do not share this with anyone.";
            $formattedPhone = preg_replace('/^09/', '+639', $identifier);

            try {
                Http::withHeaders([
                    'x-api-key' => config('services.textbee.api_key'),
                    'Content-Type' => 'application/json'
                ])->timeout(10)->post('https://api.textbee.dev/api/v1/gateway/send-sms', [
                    'deviceId'   => config('services.textbee.device_id'),
                    'recipients' => [$formattedPhone],
                    'message'    => $message
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Password Reset SMS error: ' . $e->getMessage());
            }
        }

        return redirect()->route('resident.forgot_password.verify')->with('reset_email', $identifier);
    }

    public function showVerifyCodeForm(Request $request)
    {
        if (!session('reset_email')) {
            return redirect()->route('resident.forgot_password');
        }
        return view('resident.auth.verify_reset_code', ['email' => session('reset_email')]);
    }

    public function verifyCode(Request $request)
    {
        $request->validate([
            'email' => 'required|string|max:255',
            'code' => 'required|array|size:5',
        ]);

        $identifier = trim((string) $request->input('email'));
        if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $identifier = preg_replace('/[^0-9]/', '', $identifier);
        }

        $sessionResetEmail = session('reset_email');
        if ($sessionResetEmail && $sessionResetEmail !== $identifier) {
            return redirect()->route('resident.forgot_password')
                ->withErrors(['login_id' => 'Password reset session mismatch. Please start again.']);
        }

        $attempts = (int) session('reset_code_attempts', 0);
        if ($attempts >= 5) {
            DB::table('password_reset_tokens')->where('email', $identifier)->delete();
            session()->forget(['reset_email', 'reset_code_attempts']);
            return redirect()->route('resident.forgot_password')
                ->withErrors(['login_id' => 'Too many incorrect code attempts. Please request a new reset code.']);
        }

        $codeString = strtoupper(implode('', $request->code));

        $record = DB::table('password_reset_tokens')
            ->where('email', $identifier)
            ->first();

        if (!$record) {
            session(['reset_code_attempts' => $attempts + 1]);
            return back()->withErrors(['code' => 'The verification code you entered is incorrect or expired.'])->with('reset_email', $identifier);
        }

        if (\Carbon\Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $identifier)->delete();
            session()->forget(['reset_email', 'reset_code_attempts']);
            return redirect()->route('resident.forgot_password')
                ->withErrors(['login_id' => 'Your password reset code has expired. Please request a new code.']);
        }

        $storedToken = (string) $record->token;
        $isValidCode = str_starts_with($storedToken, '$2y$') || str_starts_with($storedToken, '$2b$') || str_starts_with($storedToken, '$argon2')
            ? Hash::check($codeString, $storedToken)
            : hash_equals($storedToken, $codeString);

        if (!$isValidCode) {
            $nextAttempts = $attempts + 1;
            session(['reset_code_attempts' => $nextAttempts]);
            if ($nextAttempts >= 5) {
                DB::table('password_reset_tokens')->where('email', $identifier)->delete();
                session()->forget(['reset_email', 'reset_code_attempts']);
                return redirect()->route('resident.forgot_password')
                    ->withErrors(['login_id' => 'Too many incorrect code attempts. Please request a new reset code.']);
            }
            return back()->withErrors(['code' => 'The verification code you entered is incorrect.'])->with('reset_email', $identifier);
        }

        // Consume the one-time OTP immediately and bind a cryptographically strong reset authorization token to this session
        DB::table('password_reset_tokens')->where('email', $identifier)->delete();
        $resetAuthToken = bin2hex(random_bytes(32));

        session([
            'password_reset_verified_email' => $identifier,
            'password_reset_token'          => $resetAuthToken,
            'password_reset_expires_at'     => now()->addMinutes(15)->timestamp,
        ]);
        session()->forget(['reset_email', 'reset_code_attempts']);

        return redirect()->route('resident.forgot_password.reset')->with('verified_email', $identifier);
    }

    public function showResetPasswordForm()
    {
        $identifier = session('password_reset_verified_email');
        $resetToken = session('password_reset_token');
        $expiresAt  = (int) session('password_reset_expires_at', 0);

        if (!$identifier || !$resetToken || $expiresAt < time()) {
            session()->forget(['password_reset_verified_email', 'password_reset_token', 'password_reset_expires_at']);
            return redirect()->route('resident.forgot_password')
                ->withErrors(['login_id' => 'Your password reset session has expired. Please request a new code.']);
        }

        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone_number';
        $user = User::where($field, $identifier)->first();

        if (!$user || trim(strtolower((string) $user->role)) === 'admin' || trim(strtolower((string) $user->status)) !== 'active') {
            session()->forget(['password_reset_verified_email', 'password_reset_token', 'password_reset_expires_at']);
            return redirect()->route('resident.login');
        }

        return view('resident.auth.reset_password', ['user' => $user])->with('verified_email', $identifier);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email'       => 'required|string|max:255',
            'reset_token' => 'required|string',
            'password'    => 'required|string|min:8|confirmed',
        ]);

        $sessionIdentifier = (string) session('password_reset_verified_email', '');
        $sessionToken      = (string) session('password_reset_token', '');
        $expiresAt         = (int) session('password_reset_expires_at', 0);

        $identifier = trim((string) $request->input('email'));
        if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $identifier = preg_replace('/[^0-9]/', '', $identifier);
        }

        if (
            $sessionIdentifier === ''
            || $sessionToken === ''
            || $expiresAt < time()
            || !hash_equals($sessionIdentifier, $identifier)
            || !hash_equals($sessionToken, (string) $request->input('reset_token'))
        ) {
            session()->forget(['password_reset_verified_email', 'password_reset_token', 'password_reset_expires_at']);
            return redirect()->route('resident.forgot_password')
                ->withErrors(['login_id' => 'Unauthorized or expired password reset session. Please verify your code again.']);
        }

        $field = filter_var($sessionIdentifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone_number';
        $user = User::where($field, $sessionIdentifier)->first();

        if (!$user || trim(strtolower((string) $user->role)) === 'admin' || trim(strtolower((string) $user->status)) !== 'active') {
            session()->forget(['password_reset_verified_email', 'password_reset_token', 'password_reset_expires_at']);
            return redirect()->route('resident.login')
                ->withErrors(['email' => 'Unable to reset password for this account.']);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        // Clear reset session state and revoke any existing active sessions for the account
        session()->forget(['password_reset_verified_email', 'password_reset_token', 'password_reset_expires_at']);
        DB::table('password_reset_tokens')->where('email', $sessionIdentifier)->delete();
        try {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        } catch (\Throwable $e) {
            // Sessions table may not exist in minimal test setups
        }

        if ($field === 'email') {
            try {
                Mail::to($sessionIdentifier)->send(new PasswordChangedMail($user->name));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Password changed email error: ' . $e->getMessage());
            }
        } else {
            $message = "E-Barangay: Your account password has been successfully changed.";
            $formattedPhone = preg_replace('/^09/', '+639', $sessionIdentifier);
            try {
                Http::withHeaders([
                    'x-api-key' => config('services.textbee.api_key'),
                    'Content-Type' => 'application/json'
                ])->timeout(10)->post('https://api.textbee.dev/api/v1/gateway/send-sms', [
                    'deviceId'   => config('services.textbee.device_id'),
                    'recipients' => [$formattedPhone],
                    'message'    => $message
                ]);
            } catch (\Throwable $e) {}
        }

        return redirect()->route('resident.forgot_password.success');
    }

    public function showResetSuccess()
    {
        return view('resident.auth.password_reset_success');
    }

    // ==========================================
    // REGISTRATION & LOGOUT
    // ==========================================

    public function showRegisterForm()
    {
        return view('resident.auth.register');
    }

    /**
     * Send OTP for manual registration before Step 2
     */
    public function sendRegistrationOtp(Request $request)
    {
        $request->validate([
            'first_name'   => 'nullable|string',
            'email'        => 'nullable|email',
            'phone_number' => 'nullable|string',
            'target_type'  => 'nullable|string|in:email,phone',
        ]);

        $email = $request->email ? trim($request->email) : null;
        $rawPhone = $request->phone_number ? trim($request->phone_number) : null;
        $cleanPhone = $rawPhone ? preg_replace('/[^0-9]/', '', $rawPhone) : null;

        // Check for duplicates among non-rejected accounts (rejected users may re-register)
        if ($this->findNonRejectedUserByContact('email', $email)) {
            return response()->json([
                'success' => false,
                'field'   => 'email',
                'message' => 'This email address is already registered. Please log in instead.'
            ], 422);
        }

        if ($this->findNonRejectedUserByContact('phone_number', $cleanPhone)) {
            return response()->json([
                'success' => false,
                'field'   => 'phone_number',
                'message' => 'This mobile number is already registered. Please log in instead.'
            ], 422);
        }

        // Determine destination
        $targetType = $request->target_type;
        if (!$targetType) {
            $targetType = $email ? 'email' : 'phone';
        }

        if ($targetType === 'email') {
            if (!$email) {
                return response()->json([
                    'success' => false,
                    'message' => 'Email address is required to verify via email.'
                ], 422);
            }
            $target = $email;
        } else {
            if (!$cleanPhone) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mobile number is required to verify via SMS.'
                ], 422);
            }
            $target = $cleanPhone;
        }

        // Generate cryptographically secure 5-digit verification code
        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $target],
            ['token' => $code, 'created_at' => now()]
        );

        session([
            'reg_verify_target'   => $target,
            'reg_verify_type'     => $targetType,
            'reg_verify_attempts' => 0,
        ]);

        if ($targetType === 'email') {
            $name = $request->first_name ?: 'Resident';
            $mailSent = false;

            $mailError = null;
            $usesResendMailer = in_array(config('mail.default'), ['resend', 'resend_http'], true);

            try {
                Mail::to($target)->send(new RegistrationOtpMail($code, $name));
                $mailSent = true;
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
                \Illuminate\Support\Facades\Log::error('Registration OTP Standard Mailer Failed: ' . $e->getMessage());

                // Only fall back to direct Resend API when Resend is the active mailer
                if ($usesResendMailer) {
                    $resendKey = config('services.resend.key') ?: env('RESEND_API_KEY') ?: env('RESEND_KEY');
                    if (filled($resendKey)) {
                        try {
                            $this->sendViaResend($target, $name, $code, $resendKey);
                            $mailSent = true;
                        } catch (\Throwable $ex) {
                            $mailError = $ex->getMessage();
                            \Illuminate\Support\Facades\Log::error('Resend Direct API Fallback Failed: ' . $ex->getMessage());
                        }
                    }
                }
            }

            if (!$mailSent) {
                \Illuminate\Support\Facades\Log::error('Registration OTP email delivery failed.', [
                    'mailer' => config('mail.default'),
                    'error'  => $mailError,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to send verification email right now. Please try again shortly or verify via SMS.',
                ], 422);
            }
        } else {
            $message = "E-Barangay: {$code} is your verification code to continue registration. Valid for 15 minutes.";
            $formattedPhone = preg_replace('/^09/', '+639', $target);
            try {
                $response = Http::withHeaders([
                    'x-api-key' => config('services.textbee.api_key'),
                    'Content-Type' => 'application/json'
                ])->timeout(10)->post('https://api.textbee.dev/api/v1/gateway/send-sms', [
                    'deviceId'   => config('services.textbee.device_id'),
                    'recipients' => [$formattedPhone],
                    'message'    => $message
                ]);

                if (!$response->successful()) {
                    \Illuminate\Support\Facades\Log::error('Textbee Registration OTP SMS Error: ' . json_encode($response->json()));
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Registration OTP SMS Network Error: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success'        => true,
            'message'        => 'Verification code sent successfully.',
            'target'         => $target,
            'target_type'    => $targetType,
            'display_target' => $targetType === 'email' ? $target : preg_replace('/(\d{3})\d{4}(\d{4})/', '$1****$2', $target),
            'csrf_token'     => csrf_token(),
        ]);
    }

    /**
     * Verify OTP for manual registration before Step 2
     */
    public function verifyRegistrationOtp(Request $request)
    {
        $request->validate([
            'code'   => 'required',
            'target' => 'nullable|string',
        ]);

        $rawCode = $request->input('code');
        if (is_array($rawCode)) {
            $code = strtoupper(implode('', $rawCode));
        } else {
            $code = strtoupper(trim((string)$rawCode));
        }

        if (strlen($code) !== 5) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a valid 5-digit verification code.'
            ], 422);
        }

        $target = $request->input('target') ?: session('reg_verify_target');
        if (!$target) {
            return response()->json([
                'success' => false,
                'message' => 'No active verification session found. Please request a new code.'
            ], 422);
        }

        if (!filter_var($target, FILTER_VALIDATE_EMAIL)) {
            $target = preg_replace('/[^0-9]/', '', $target);
        }

        $attempts = (int) session('reg_verify_attempts', 0);
        if ($attempts >= 5) {
            DB::table('password_reset_tokens')->where('email', $target)->delete();
            session()->forget(['reg_verify_attempts']);
            return response()->json([
                'success' => false,
                'message' => 'Too many incorrect attempts. Please request a new verification code.'
            ], 429);
        }

        $record = DB::table('password_reset_tokens')
            ->where('email', $target)
            ->first();

        if (!$record || !hash_equals((string) $record->token, $code)) {
            session(['reg_verify_attempts' => $attempts + 1]);
            return response()->json([
                'success' => false,
                'message' => 'The verification code you entered is incorrect.'
            ], 422);
        }

        if (\Carbon\Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $target)->delete();
            session()->forget(['reg_verify_attempts']);
            return response()->json([
                'success' => false,
                'message' => 'This verification code has expired. Please request a new code.'
            ], 422);
        }

        DB::table('password_reset_tokens')->where('email', $target)->delete();
        session()->forget(['reg_verify_attempts']);

        session([
            'reg_verified_target' => $target,
            'reg_verified_at'     => now(),
        ]);

        return response()->json([
            'success'         => true,
            'message'         => 'Identity verified successfully!',
            'verified_target' => $target,
            'csrf_token'      => csrf_token(),
        ]);
    }

    public function register(Request $request)
    {
        // ==========================================
        // STEP 1: Validate all 4 steps at once
        // ==========================================
        $isGoogleSubmit = !empty(session('google_reg_id'));
        $passwordRules  = $isGoogleSubmit ? ['nullable'] : ['required', 'min:8', 'confirmed'];

        $request->validate([
            // Step 1 — Personal Profile
            'last_name'     => ['required', 'string', 'max:255'],
            'first_name'    => ['required', 'string', 'max:255'],
            'middle_name'   => ['nullable', 'string', 'max:255'],
            'suffix'        => ['nullable', 'string', 'max:20'],
            'birthdate'     => ['required', 'date'],
            'age'           => ['required', 'integer', 'min:0', 'max:150'],
            'birthplace'    => ['required', 'string', 'max:255'],
            'gender'        => ['required', 'string'],
            'civil_status'  => ['required', 'string'],
            'nationality'   => ['required', 'string', 'max:100'],
            'occupation'    => ['required', 'string', 'max:150'],

            // Step 1 — Residency & Contact
            'purok'             => ['required', 'string', 'max:100'],
            'sitio'             => ['nullable', 'string', 'max:100'],
            'barangay_address'  => ['required', 'string'],
            'municipality'      => ['required', 'string'],
            'zip_code'          => ['required', 'string'],
            'phone_number'      => $isGoogleSubmit ? ['nullable', 'string'] : ['required_without:email', 'nullable', 'string'],
            'email'             => ['required_without:phone_number', 'nullable', 'email', 'max:255'],

            // Step 2 — Account Setup (password optional for Google users)
            'password' => $passwordRules,

            // Step 3 — Admin & Face Verification
            'id_type'            => ['required', 'string', 'max:100'],
            'proof_of_residency' => ['required', 'file', 'mimes:jpeg,png,jpg,pdf', 'extensions:jpeg,png,jpg,pdf', 'max:10240'],
            'selfie_photo'       => $request->hasFile('selfie_photo')
                ? ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'extensions:jpeg,png,jpg,webp', 'max:10240']
                : ['nullable', 'string', 'max:7000000'],
            'selfie_upload'      => ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'extensions:jpeg,png,jpg,webp', 'max:10240'],

            // Step 4 — Compliance
            'terms'   => ['accepted'],
            'privacy' => ['accepted'],
        ], [
            'phone_number.required_without' => 'Please provide either a mobile number or an email address.',
            'email.required_without'        => 'Please provide either an email address or a mobile number.',
        ]);

        // ==========================================
        // STEP 2: Check for duplicate email/phone among non-rejected accounts
        // ==========================================
        $actualEmail = $request->filled('email') ? trim($request->email) : null;
        $actualPhone = $request->phone_number ? preg_replace('/[^0-9]/', '', $request->phone_number) : null;

        if ($this->findNonRejectedUserByContact('email', $actualEmail)) {
            return back()->withErrors(['email' => 'This email address is already registered.'])->withInput();
        }

        if ($this->findNonRejectedUserByContact('phone_number', $actualPhone)) {
            return back()->withErrors(['phone_number' => 'This mobile number is already registered.'])->withInput();
        }

        // Security check: Check if user pre-verified before Step 2
        // Google sign-ups are treated as pre-verified since Google already verified the email.
        $googleId     = session('google_reg_id');
        $isGoogleUser = !empty($googleId) && session('google_reg_email') === $actualEmail;

        if (!$isGoogleUser) {
            $verifiedTarget = session('reg_verified_target');
            $isPreVerified  = ($verifiedTarget && ($verifiedTarget === $actualEmail || $verifiedTarget === $actualPhone));

            if (!$isPreVerified) {
                return back()->withErrors([
                    'email' => 'Please verify your email address or mobile number before proceeding.'
                ])->withInput();
            }
        }

        // ==========================================
        // STEP 3: Handle ID file upload & Face Verification
        // ==========================================
        $imagePath = null;
        if ($request->hasFile('proof_of_residency')) {
            $imagePath = StoredFileService::storeUploadedFile($request->file('proof_of_residency'), 'residency_proofs', 'public');
        }

        $selfiePath = null;
        if (!$request->hasFile('selfie_photo') && $request->filled('selfie_photo') && is_string($request->selfie_photo)) {
            if (preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/s', trim($request->selfie_photo), $matches)) {
                $decoded = base64_decode($matches[2], true);
                if ($decoded !== false && strlen($decoded) > 0 && strlen($decoded) <= 5 * 1024 * 1024 && $this->hasValidImageSignature($decoded)) {
                    $ext = $matches[1] === 'png' ? 'png' : ($matches[1] === 'webp' ? 'webp' : 'jpg');
                    $selfieFileName = 'selfie_' . Str::random(24) . '.' . $ext;
                    StoredFileService::put('selfies/' . $selfieFileName, $decoded, 'public');
                    $selfiePath = 'selfies/' . $selfieFileName;
                } else {
                    return back()->withErrors(['selfie_photo' => 'Invalid selfie image data provided.'])->withInput();
                }
            } else {
                return back()->withErrors(['selfie_photo' => 'Invalid selfie image format.'])->withInput();
            }
        } elseif ($request->hasFile('selfie_upload')) {
            $selfiePath = StoredFileService::storeUploadedFile($request->file('selfie_upload'), 'selfies', 'public');
        } elseif ($request->hasFile('selfie_photo')) {
            $selfiePath = StoredFileService::storeUploadedFile($request->file('selfie_photo'), 'selfies', 'public');
        }

        // ==========================================
        // STEP 4: Compose the legacy "name" field
        // ==========================================
        $firstName   = strtoupper(trim($request->first_name));
        $middleName  = $request->filled('middle_name') ? strtoupper(trim($request->middle_name)) : null;
        $lastName    = strtoupper(trim($request->last_name));
        $suffix      = $request->filled('suffix') ? strtoupper(trim($request->suffix)) : null;
        $birthplace  = strtoupper(trim($request->birthplace));
        $nationality = strtoupper(trim($request->nationality));
        $occupation  = strtoupper(trim($request->occupation));
        $purok       = strtoupper(trim($request->purok));
        $sitio       = $request->filled('sitio') ? strtoupper(trim($request->sitio)) : null;
        $barangay    = strtoupper(trim($request->barangay_address));
        $municipality= strtoupper(trim($request->municipality));

        $nameParts = array_filter([$firstName, $middleName, $lastName, $suffix]);
        $composedName = implode(' ', $nameParts);

        // ==========================================
        // STEP 5: Create user or re-submit a previously rejected account (Pre-verified!)
        // ==========================================
        $passwordValue = $isGoogleUser ? null : Hash::make($request->password);

        $userAttributes = [
            'name'          => $composedName,
            'first_name'    => $firstName,
            'middle_name'   => $middleName,
            'last_name'     => $lastName,
            'suffix'        => $suffix,
            'email'         => $actualEmail,
            'phone_number'  => $actualPhone,
            'password'      => $passwordValue,
            'google_id'     => $isGoogleUser ? $googleId : null,
            'birthdate'     => $request->birthdate,
            'age'           => $request->age,
            'birthplace'    => $birthplace,
            'gender'        => $request->gender,
            'civil_status'  => $request->civil_status,
            'nationality'   => $nationality,
            'occupation'    => $occupation,

            // Address
            'purok'             => $purok,
            'sitio'             => $sitio,
            'barangay_address'  => $barangay,
            'municipality'      => $municipality,
            'zip_code'          => $request->zip_code,

            // Admin verification & Face Verification
            'id_type'            => $request->id_type,
            'proof_of_residency' => $imagePath,
            'selfie_photo'       => $selfiePath,
            'face_verified_at'   => $selfiePath ? now() : null,
            'security_pin'       => null,

            // Defaults (Pre-verified, awaiting admin approval)
            'role'              => 'Resident',
            'status'            => 'pending_approval',
        ];

        $rejectedByEmail = $this->findRejectedUserByContact('email', $actualEmail);
        $rejectedByPhone = $this->findRejectedUserByContact('phone_number', $actualPhone);
        $rejectedUser = $rejectedByEmail ?? $rejectedByPhone;

        if ($rejectedUser) {
            if ($rejectedByEmail && $rejectedByPhone && $rejectedByPhone->id !== $rejectedUser->id) {
                $rejectedByPhone->update(['phone_number' => null]);
            }

            if ($rejectedUser->proof_of_residency && $rejectedUser->proof_of_residency !== $imagePath) {
                StoredFileService::delete($rejectedUser->proof_of_residency, ['residency_proofs', 'valid_ids']);
            }
            if ($rejectedUser->selfie_photo && $rejectedUser->selfie_photo !== $selfiePath) {
                StoredFileService::delete($rejectedUser->selfie_photo, ['selfies']);
            }

            $rejectedUser->update($userAttributes);
            $user = $rejectedUser->fresh();
        } else {
            $userId = 'USR-' . str_pad(rand(0, 99999), 5, '0', STR_PAD_LEFT);
            $user = User::create(array_merge(['user_id' => $userId], $userAttributes));
        }

        // Mark as verified since verified prior to Step 2
        $user->markEmailAsVerified();

        // Notify admins about the new pending registration
        $admins = User::where('role', 'Admin')->get();
        foreach ($admins as $admin) {
            try {
                $admin->notify(new \App\Notifications\NewUserRegistrationNotification($user));
            } catch (\Throwable $e) {}
        }

        // Clean up session (including Google data)
        session()->forget([
            'reg_verified_target', 'reg_verify_target', 'reg_verify_type', 'reg_verified_at',
            'google_reg_email', 'google_reg_name', 'google_reg_id',
        ]);

        // Log user out so they see the pending approval screen cleanly
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $notifyMethod = empty($user->email) ? 'phone' : 'email';
        return redirect(route('resident.pending') . '?notify=' . $notifyMethod);
    }

    // Show the Phone OTP Screen
    public function showVerifyPhoneForm()
    {
        $phone = session('phone_number') ?? Auth::user()->phone_number;
        
        if (!$phone) {
            return redirect()->route('resident.dashboard');
        }
        
        return view('resident.auth.verify_phone', ['phone' => $phone]);
    }

    // Process the Phone OTP Screen
    public function verifyPhoneCode(Request $request)
    {
        $request->validate([
            'code' => 'required|array|size:5',
        ]);

        $user = Auth::user();
        $boundPhone = preg_replace('/[^0-9]/', '', (string) ($user->phone_number ?? ''));
        if ($boundPhone === '') {
            return back()->withErrors(['code' => 'No mobile number is associated with your account.']);
        }

        $codeString = implode('', $request->code);

        $record = DB::table('password_reset_tokens')
            ->where('email', $boundPhone)
            ->first();

        if (!$record || !hash_equals((string) $record->token, $codeString)) {
            return back()->withErrors(['code' => 'The verification code you entered is incorrect.'])->with('phone_number', $boundPhone);
        }

        if (\Carbon\Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $boundPhone)->delete();
            return back()->withErrors(['code' => 'This verification code has expired. Please request a new code.'])->with('phone_number', $boundPhone);
        }

        // Clean up token
        DB::table('password_reset_tokens')->where('email', $boundPhone)->delete();

        // Mark the account as verified
        $user->email_verified_at = now();
        $user->save();

        if ($user->proof_of_residency) {
            $user->update(['status' => 'pending_approval']);

            $admins = User::where('role', 'Admin')->get();
            foreach ($admins as $admin) {
                $admin->notify(new \App\Notifications\NewUserRegistrationNotification($user));
            }

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect(route('resident.pending') . '?notify=phone');
        }

        return redirect()->route('register.complete');
    }

    // ==========================================
    // PIN SETUP LOGIC
    // ==========================================
    public function setupPin(Request $request)
    {
        $user = Auth::user();

        if (trim(strtolower((string) $user->role)) === 'admin') {
            return redirect()->route('admin.dashboard')->withErrors(['error' => 'Administrator accounts cannot access the Resident Portal.']);
        }

        if (!is_null($user->security_pin)) {
            return back()->withErrors(['security_pin' => 'A security PIN is already configured on your account.']);
        }

        $request->validate([
            'security_pin' => 'required|digits:6|confirmed',
        ]);
        
        $user->security_pin = bcrypt($request->security_pin);
        $user->save();

        return back()->with('success', 'Security PIN successfully established! You can now use it for quick logins.');
    }

    // ==========================================
    // SESSION LOCK LOGIC
    // ==========================================
    public function lockSession(Request $request)
    {
        $request->session()->put('is_locked', true);
        return response()->json(['success' => true]);
    }

    public function unlockSession(Request $request)
    {
        $request->validate([
            'security_pin' => 'required|digits:6',
        ]);

        $user = Auth::user();

        if (Hash::check($request->security_pin, $user->security_pin)) {
            $request->session()->forget('is_locked');
            return back()->with('success', 'Session unlocked.');
        }

        $request->session()->put('is_locked', true);
        return back()->withErrors(['security_pin' => 'Incorrect PIN. Please try again.']);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('resident.login');
    }

    // ==========================================
    // HELPER: The Traffic Cop
    // ==========================================
    private function smartRedirect($user)
    {
        $status = trim(strtolower($user->status));

        if ($status === 'active') {
            return redirect()->intended(route('resident.dashboard'));
        } elseif ($status === 'pending_approval') {
            return redirect()->route('resident.pending');
        } elseif ($status === 'incomplete') {
            if (!$user->hasVerifiedEmail()) {
                return redirect()->route('verification.notice');
            }
            return redirect()->route('register.complete');
        } else {
            Auth::logout();
            return redirect()->route('resident.login')->withErrors(['email' => 'Your account access has been revoked or denied.']);
        }
    }

    private function smartRedirectJson($user)
    {
        $status = trim(strtolower($user->status));

        if ($status === 'active') {
            return response()->json([
                'success' => true,
                'redirect' => session()->pull('url.intended', route('resident.dashboard')),
            ]);
        }

        if ($status === 'pending_approval') {
            return response()->json(['success' => true, 'redirect' => route('resident.pending')]);
        }

        if ($status === 'incomplete') {
            if (!$user->hasVerifiedEmail()) {
                return response()->json(['success' => true, 'redirect' => route('verification.notice')]);
            }
            return response()->json(['success' => true, 'redirect' => route('register.complete')]);
        }

        Auth::logout();
        return response()->json([
            'success' => false,
            'message' => 'Your account access has been revoked or denied.',
        ], 422);
    }

    private function rememberIntendedUrl(?string $intended): void
    {
        if (!is_string($intended) || $intended === '') {
            return;
        }

        if (!str_starts_with($intended, '/resident/request-document') && $intended !== '/home') {
            return;
        }

        if (str_contains($intended, '://') || str_contains($intended, '..')) {
            return;
        }

        session()->put('url.intended', $intended);
    }

    protected function verifyRecaptchaToken(?string $token): bool
    {
        if (blank($token)) {
            return false;
        }

        $secret = config('services.recaptcha.secret_key');
        if (blank($secret)) {
            return true;
        }

        try {
            $response = Http::asForm()->timeout(5)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret'   => $secret,
                'response' => $token,
            ]);

            $data = $response->json();
            if (is_array($data) && ($data['success'] ?? false) === true) {
                return true;
            }

            \Log::warning('reCAPTCHA verification rejected.', [
                'error_codes' => $data['error-codes'] ?? [],
            ]);

            return false;
        } catch (\Throwable $e) {
            \Log::warning('reCAPTCHA verification connection issue: ' . $e->getMessage());
            return false;
        }
    }

    private function hasValidImageSignature(string $bytes): bool
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return true;
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return true;
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return true;
        }

        return @getimagesizefromstring($bytes) !== false;
    }

    protected function sendViaResend(string $to, string $name, string $code, string $apiKey): bool
    {
        $html = view('emails.registration_otp', [
            'code' => $code,
            'name' => $name,
        ])->render();

        $fromAddress = config('services.resend.from_address') ?: env('RESEND_FROM_ADDRESS', 'onboarding@resend.dev');
        $fromName = config('mail.from.name', 'E-Barangay Cogon East');

        $response = Http::withToken($apiKey)
            ->timeout(10)
            ->post('https://api.resend.com/emails', [
                'from'    => "{$fromName} <{$fromAddress}>",
                'to'      => [$to],
                'subject' => "E-Barangay - Your Verification Code ({$code})",
                'html'    => $html,
            ]);

        if (!$response->successful()) {
            throw new \Exception('Resend API error: ' . $response->body());
        }

        return true;
    }

    protected function sendViaBrevo(string $to, string $name, string $code, string $apiKey): bool
    {
        $html = view('emails.registration_otp', [
            'code' => $code,
            'name' => $name,
        ])->render();

        $fromAddress = config('mail.from.address', 'cogoneast.system@gmail.com');
        $fromName = config('mail.from.name', 'E-Barangay Cogon East');

        $response = Http::withHeaders([
            'api-key' => $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])
        ->timeout(10)
        ->post('https://api.brevo.com/v3/smtp/email', [
            'sender' => ['name' => $fromName, 'email' => $fromAddress],
            'to' => [['email' => $to, 'name' => $name]],
            'subject' => "E-Barangay - Your Verification Code ({$code})",
            'htmlContent' => $html,
        ]);

        if (!$response->successful()) {
            throw new \Exception('Brevo API error: ' . $response->body());
        }

        return true;
    }

    private function findNonRejectedUserByContact(string $column, ?string $value): ?User
    {
        if (!$value) {
            return null;
        }

        return User::where($column, $value)
            ->whereRaw("LOWER(COALESCE(status, '')) != 'rejected'")
            ->first();
    }

    private function findRejectedUserByContact(string $column, ?string $value): ?User
    {
        if (!$value) {
            return null;
        }

        return User::where($column, $value)
            ->whereRaw("LOWER(COALESCE(status, '')) = 'rejected'")
            ->first();
    }
}