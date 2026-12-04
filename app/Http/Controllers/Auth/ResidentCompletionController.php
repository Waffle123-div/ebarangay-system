<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use App\Notifications\NewUserRegistrationNotification;
use App\Services\StoredFileService;

class ResidentCompletionController extends Controller
{
    // Show the Steps Form
    public function showForm()
    {
        $user = Auth::user();
        
        if ($user->status !== 'incomplete') {
            return redirect()->route('resident.login')->withErrors(['email' => 'Your account is already being processed or is approved.']);
        }

        return view('resident.complete_registration', compact('user'));
    }

    // Handle the final submission (Step 3)
    public function submitForm(Request $request)
    {
        $user = Auth::user();

        if ($user->status !== 'incomplete') {
            return redirect()->route('resident.login')->withErrors([
                'email' => 'Your account is already being processed or is approved.',
            ]);
        }

        // 1. Base validation rules (Everyone needs these)
        $rules = [
            'terms' => 'accepted',
            'id_type' => 'required|string|max:100',
            'proof_of_residency' => 'required|file|mimes:jpeg,png,jpg,pdf|extensions:jpeg,png,jpg,pdf|max:10240',
            'selfie_upload' => 'nullable|file|image|mimes:jpeg,png,jpg,webp|extensions:jpeg,png,jpg,webp|max:10240',
            'selfie_photo' => $request->hasFile('selfie_photo')
                ? 'nullable|file|image|mimes:jpeg,png,jpg,webp|extensions:jpeg,png,jpg,webp|max:10240'
                : 'nullable|string|max:7000000',
        ];

        // 2. Only require these if they signed up with Google!
        if ($user->google_id) {
            $rules['password'] = 'required|min:8';
            $rules['birthdate'] = 'required|date';
            $rules['gender'] = 'required|string|max:50';
        }

        $request->validate($rules);

        // 3. Handle the ID Upload
        $imagePath = null;
        if ($request->hasFile('proof_of_residency')) {
            $imagePath = StoredFileService::storeUploadedFile($request->file('proof_of_residency'), 'residency_proofs', 'public');
        }

        // 4. Prepare the base data to update
        $updateData = [
            'id_type' => $request->id_type,
            'proof_of_residency' => $imagePath ?? null,
            'status' => 'pending_approval',
        ];

        if (!$request->hasFile('selfie_photo') && $request->filled('selfie_photo') && is_string($request->selfie_photo)) {
            if (preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/s', trim($request->selfie_photo), $matches)) {
                $decoded = base64_decode($matches[2], true);
                if ($decoded !== false && strlen($decoded) > 0 && strlen($decoded) <= 5 * 1024 * 1024 && $this->hasValidImageSignature($decoded)) {
                    $ext = $matches[1] === 'png' ? 'png' : ($matches[1] === 'webp' ? 'webp' : 'jpg');
                    $selfieFileName = 'selfie_' . \Illuminate\Support\Str::random(24) . '.' . $ext;
                    StoredFileService::put('selfies/' . $selfieFileName, $decoded, 'local');
                    $updateData['selfie_photo'] = 'selfies/' . $selfieFileName;
                    $updateData['face_verified_at'] = now();
                } else {
                    return back()->withErrors(['selfie_photo' => 'Invalid selfie image data provided.'])->withInput();
                }
            } else {
                return back()->withErrors(['selfie_photo' => 'Invalid selfie image format.'])->withInput();
            }
        } elseif ($request->hasFile('selfie_upload') || $request->hasFile('selfie_photo')) {
            $file = $request->file('selfie_upload') ?: $request->file('selfie_photo');
            $updateData['selfie_photo'] = StoredFileService::storeUploadedFile($file, 'selfies', 'local');
            $updateData['face_verified_at'] = now();
        }

        // 5. If they came from Google, add their extra details to the update
        if ($user->google_id) {
            $updateData['password'] = Hash::make($request->password);
            $updateData['birthdate'] = $request->birthdate;
            $updateData['gender'] = $request->gender;
        }

        // THE FIX: 100% foolproof check. If they have no email, they MUST be a phone user.
        $notifyMethod = empty($user->email) ? 'phone' : 'email';

        // Update the User in the Database
        $user->update($updateData);

        // Notify all admin users about the new pending registration
        $admins = User::where('role', 'Admin')->get();
        foreach ($admins as $admin) {
            $admin->notify(new NewUserRegistrationNotification($user));
        }

        // STRICT LOGOUT: Kick them out to Waiting Room 2!
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // THE FIX: Hardcode the query string so Laravel doesn't scramble the "=" sign!
        return redirect(route('resident.pending') . '?notify=' . $notifyMethod);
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
}