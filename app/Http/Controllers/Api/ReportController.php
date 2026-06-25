<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Models\ReportFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\JsonResponse;  // Add this line
use Illuminate\Support\Facades\Log;

class ReportController extends Controller
{
    public function adminIndex(Request $request): JsonResponse
    {
        try {
            $perPage = $request->input('per_page', 15);
            $search = $request->input('search');
            $category = $request->input('category');
            $status = $request->input('status');
            $urgency = $request->input('urgency');

            $query = Report::with(['user:id,name,email', 'files']);

            // Apply search
            if ($search) {
                $query->where(function($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%")
                      ->orWhere('report_id', 'like', "%{$search}%")
                      ->orWhere('location', 'like', "%{$search}%");
                });
            }

            // Apply filters
            if ($category && $category !== 'all') {
                $query->where('category', $category);
            }

            if ($status && $status !== 'all') {
                $query->where('status', $status);
            }

            if ($urgency && $urgency !== 'all') {
                $query->where('urgency', $urgency);
            }

            // Order by newest first
            $query->orderBy('created_at', 'desc');

            // Paginate results
            $reports = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => $reports
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching admin reports: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch reports',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal server error'
            ], 500);
        }
    }
    public function getUserReports(Request $request)
{
    try {
        // Get the authenticated user
        $user = $request->user();
        
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 401);
        }

        // Fetch all reports for this user with files relationship
        $reports = \App\Models\Report::where('user_id', $user->id)
            ->with('files') // Include uploaded files if the relationship exists
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($report) {
                return [
                    'id' => $report->id,
                    'report_id' => $report->report_id,
                    'title' => $report->title,
                    'category' => $report->category,
                    'description' => $report->description,
                    'location' => $report->location,
                    'urgency' => $report->urgency ?? 'medium',
                    'status' => $report->status ?? 'pending',
                    'date' => $report->created_at->format('M d, Y'),
                    'created_at' => $report->created_at->toISOString(),
                    'updated_at' => $report->updated_at->toISOString(),
                ];
            });

        return response()->json([
            'success' => true,
            'reports' => $reports,
            'count' => $reports->count()
        ]);

    } catch (\Exception $e) {
        Log::error('Error fetching user reports: ' . $e->getMessage());
        
        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch reports',
            'error' => config('app.debug') ? $e->getMessage() : 'Internal server error'
        ], 500);
    }
}
    public function submit(Request $request)
    {
        // Validate the request
        $validator = Validator::make($request->all(), [
            'category' => 'required|in:road,streetlight,garbage,drainage,traffic,vandalism,noise,other',
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'location' => 'required|string|max:255',
            'urgency' => 'required|in:low,medium,high',
            'timestamp' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Create the report
            $report = Report::create([
                'user_id' => $request->user()->id,
                'category' => $request->category,
                'title' => $request->title,
                'description' => $request->description,
                'location' => $request->location,
                'urgency' => $request->urgency,
                'status' => 'pending',
                'timestamp' => $request->timestamp,
            ]);

            // Handle file uploads
            $uploadedFiles = [];
            foreach ($request->allFiles() as $key => $file) {
                if (strpos($key, 'file_') === 0) {
                    // Validate file
                    $validator = Validator::make(
                        [$key => $file],
                        [$key => 'required|file|max:10240|mimes:jpg,jpeg,png,gif,mp4,mov,avi']
                    );

                    if ($validator->fails()) {
                        continue; // Skip invalid files
                    }

                    // Determine file type
                    $mimeType = $file->getMimeType();
                    $type = str_starts_with($mimeType, 'image/') ? 'image' : 'video';

                    // Store the file
                    $path = $file->store('reports/' . $report->id, 'public');

                    // Create file record
                    $reportFile = ReportFile::create([
                        'report_id' => $report->id,
                        'name' => $file->getClientOriginalName(),
                        'path' => $path,
                        'type' => $type,
                        'size' => $file->getSize(),
                    ]);

                    $uploadedFiles[] = [
                        'id' => $reportFile->id,
                        'name' => $reportFile->name,
                        'url' => $reportFile->url,
                    ];
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Report submitted successfully',
                'data' => [
                    'report_id' => $report->report_id,
                    'id' => $report->id,
                    'status' => $report->status,
                    'files' => $uploadedFiles,
                ]
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit report: ' . $e->getMessage()
            ], 500);
        }
    }
public function updateStatus(Request $request, $reportId): \Illuminate\Http\JsonResponse
{
    try {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:pending,in_progress,resolved,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $report = Report::findOrFail($reportId);
        
        $report->update([
            'status' => $request->status
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Report status updated successfully',
            'data' => $report->fresh(['user:id,name,email', 'files'])
        ]);

    } catch (\Exception $e) {
        Log::error('Error updating report status: ' . $e->getMessage());
        
        return response()->json([
            'success' => false,
            'message' => 'Failed to update report status',
            'error' => config('app.debug') ? $e->getMessage() : 'Internal server error'
        ], 500);
    }
}
    public function index(Request $request)
    {
        $reports = Report::with(['files', 'user'])
            ->where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $reports
        ]);
    }

    public function show(Request $request, $id)
    {
        $report = Report::with(['files', 'user'])
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $report
        ]);
    }
}