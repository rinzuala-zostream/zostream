<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class VerifyOTPController extends Controller
{
    public function __construct(private readonly OTPController $otp) {}

    public function verify(Request $request)
    {
        // Keep legacy clients on the same OTP storage and verification path.
        return $this->otp->verify($request);
    }
}
