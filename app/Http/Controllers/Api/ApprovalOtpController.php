<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\ApprovalOtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApprovalOtpController extends Controller
{
    /** Manager "Resend OTP" dabaye: admin ke number par naya OTP (60 sec gap ke baad). */
    public function resend(Request $request, ApprovalOtpService $otp)
    {
        $data = $request->validate([
            'action' => 'required|in:'.implode(',', ApprovalOtpService::ACTIONS),
            'subject_id' => 'required|integer',
        ]);

        $user = Auth::user();

        if (! $otp->required($user)) {
            return response()->json(['status' => true, 'message' => 'OTP is not required for admin.']);
        }

        $res = $otp->issue($user, $data['action'], (int) $data['subject_id']);

        return response()->json($res['body'], $res['status']);
    }

    /** Admin apna OTP wala mobile number set kare (is store ke sab manager ke OTP isi par jayenge). */
    public function setAdminPhone(Request $request, ApprovalOtpService $otp)
    {
        $user = Auth::user();

        if ($user->role !== 'admin') {
            return response()->json(['status' => false, 'message' => 'Only the admin can set this number.'], 403);
        }

        $request->validate(['phone' => 'required|string|max:20']);

        $e164 = $otp->e164($request->phone);
        if ($e164 === null) {
            return response()->json(['status' => false, 'message' => 'Enter a valid 10 digit Indian mobile number.'], 422);
        }

        Store::where('id', $user->store_id)->update(['otp_phone' => substr($e164, -10)]);

        return response()->json(['status' => true, 'message' => 'Admin OTP number saved.', 'phone' => substr($e164, -10)]);
    }

    public function adminPhone(ApprovalOtpService $otp)
    {
        $user = Auth::user();
        $phone = $otp->adminPhone((int) $user->store_id);

        return response()->json([
            'status' => true,
            'phone' => $phone ? substr($phone, -10) : null,
        ]);
    }
}