<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\JobPostResource;
use App\Models\Category;
use App\Models\JobPost;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    /**
     * Ringkasan beranda: kategori, task terbaru, dan statistik marketplace.
     */
    public function index(Request $request): JsonResponse
    {
        $categories = Category::whereNull('parent_id')
            ->with(['children'])
            ->orderBy('sort_order')
            ->get();

        $latestJobs = JobPost::published()
            ->with(['category', 'city', 'employer.employerProfile'])
            ->latest('published_at')
            ->limit(8)
            ->get();

        return response()->json([
            'data' => [
                'categories' => CategoryResource::collection($categories)->toArray($request),
                'latest_jobs' => JobPostResource::collection($latestJobs)->toArray($request),
                'stats' => [
                    'total_jobs' => JobPost::published()->count(),
                    'total_workers' => User::whereHas('workerProfile')->count(),
                    'total_employers' => User::whereHas('employerProfile')->count(),
                    'completed_orders' => Order::where('status', OrderStatus::Completed)->count(),
                ],
            ],
        ]);
    }
}
