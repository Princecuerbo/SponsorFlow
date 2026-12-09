<?php

namespace App\Http\Middleware;

use App\Enums\SleFheStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireSleFheVerification
{
    public function handle(Request $request, Closure $next): Response
    {
        $profile = $request->user()?->studentProfile;

        if ($profile?->isSleFheVerified()) {
            return $next($request);
        }

        $status = $profile?->sle_fhe_status ?? SleFheStatus::Unverified->value;
        $message = match ($status) {
            SleFheStatus::PendingReview->value => 'Your SLE-FHE verification is pending FASSG review. Sponsorship Opportunities will be available after verification.',
            SleFheStatus::Rejected->value => 'Your SLE-FHE verification was not approved. Update your information and submit a new request before accessing Sponsorship Opportunities.',
            default => 'Complete SLE-FHE verification before accessing Sponsorship Opportunities or starting an application.',
        };

        if ($request->expectsJson() || $request->routeIs('api.programs.check-eligibility')) {
            return response()->json([
                'message' => $message,
                'status' => 'verification_required',
                'sle_fhe_status' => $status,
                'redirect' => route('student.sle-fhe'),
            ], 403);
        }

        return redirect()
            ->route('student.sle-fhe')
            ->with('warning', $message);
    }
}
