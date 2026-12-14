<?php

namespace App\Http\Controllers;

use App\Services\PolicyNotices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dashboard notice of announced policy changes, and its "I've read it". */
class PolicyNoticeController extends Controller
{
    public function index(Request $request, PolicyNotices $notices): JsonResponse
    {
        return response()->json(['data' => $notices->pending($request->account())]);
    }

    public function acknowledge(Request $request, PolicyNotices $notices): JsonResponse
    {
        $keys = $notices->acknowledge($request->account(), $request->user(), $request);

        return response()->json(['data' => ['acknowledged' => $keys]]);
    }
}
