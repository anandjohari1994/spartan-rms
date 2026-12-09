<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Candidate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class CandidateController extends Controller
{
    public function getCandidatesByEmails(Request $request): JsonResponse
    {
        // Validate request
        $validated = $request->validate([
            'emails' => ['required', 'array', 'min:1'],
            'emails.*' => ['required', 'email'],
        ]);

        // Fetch matching candidates
        $candidates = Candidate::query()
            ->whereIn('email', $validated['emails'])
            ->select('candidate_code', 'email', 'full_name')
            ->get();

        return response()->json([
            'status' => true,
            'message' => 'Candidates fetched successfully.',
            'data' => $candidates,
        ], 200);
    }
}
