<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $data = $this->prepareDashboardData($request);
        
        return view('dashboard', $data);
    }

    public function indexAjax(Request $request): JsonResponse
    {
        $data = $this->prepareDashboardData($request);
        
        // Return rendered HTML instead of JSON for easier AJAX insertion
        $html = view('dashboard-content', $data)->render();
        
        return response()->json(['html' => $html]);
    }

    private function prepareDashboardData(Request $request): array
    {
        $range = $request->query('range', 'all');
        if (! in_array($range, ['all', 'today', 'week'], true)) {
            $range = 'all';
        }

        // Get year parameter for trends (default to current year)
        $trendsYear = (int) $request->query('trends_year', now()->year);
        // Validate year (between 2020 and current year + 1)
        if ($trendsYear < 2020 || $trendsYear > now()->year + 1) {
            $trendsYear = now()->year;
        }

        $baseQuery = $this->scopeForDashboard(ServiceRequest::query());
        if ($range === 'today') {
            $baseQuery->whereDate('created_at', today());
        }

        if ($range === 'week') {
            $baseQuery->whereBetween('created_at', [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]);
        }

        $chatBaseQuery = $this->scopeForDashboard(
            ServiceRequest::query()->whereNotNull('contact_chat_requested_at')
        );

        if ($range === 'today') {
            $chatBaseQuery->whereDate('contact_chat_requested_at', today());
        }

        if ($range === 'week') {
            $chatBaseQuery->whereBetween('contact_chat_requested_at', [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]);
        }

        $user = Auth::user();
        $userId = (int) ($user?->id ?? 0);
        $isSuperAdmin = strtolower(trim((string) ($user?->role ?? ''))) === 'super admin';
        $receiverStats = collect();
        $receiverSummary = [
            'total' => 0,
            'received_open' => 0,
            'assigned_open' => 0,
        ];
        $totalRequests = (clone $baseQuery)->count();
        $todayRequests = $this->scopeForDashboard(ServiceRequest::query())
            ->whereDate('created_at', today())
            ->count();
        $thisWeekRequests = $this->scopeForDashboard(ServiceRequest::query())
            ->whereBetween('created_at', [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ])
            ->count();
        $uniqueOffices = Office::where('is_active', true)->count();
        $pendingRequests = (clone $baseQuery)->where('status', 'pending')->whereNull('received_by_user_id')->count();
        $checkingRequests = $isSuperAdmin
            ? (clone $baseQuery)->where('status', 'checking')->count()
            : (clone $baseQuery)->where('status', 'checking')->where('received_by_user_id', $userId)->count();
        $ongoingRequests = $isSuperAdmin
            ? (clone $baseQuery)->where('status', 'ongoing')->count()
            : (clone $baseQuery)->where('status', 'ongoing')->where('received_by_user_id', $userId)->count();
        $approvedRequests = $isSuperAdmin
            ? (clone $baseQuery)->where('status', 'approved')->count()
            : (clone $baseQuery)->where('status', 'approved')->where('received_by_user_id', $userId)->count();
        $unresolvedRequests = $pendingRequests + $checkingRequests;
        if ($isSuperAdmin) {
            $receivedRequests = (clone $baseQuery)->whereNotNull('received_by_user_id')->count();
            $receivedCheckingRequests = (clone $baseQuery)->where('status', 'checking')->count();
            $receivedApprovedRequests = (clone $baseQuery)->where('status', 'approved')->count();
            $receivedOngoingRequests = (clone $baseQuery)->where('status', 'ongoing')->count();
        } else {
            $receivedRequests = $userId > 0
                ? (clone $baseQuery)->where('received_by_user_id', $userId)->count()
                : 0;
            $receivedCheckingRequests = $userId > 0
                ? (clone $baseQuery)
                    ->where('received_by_user_id', $userId)
                    ->where('status', 'checking')
                    ->count()
                : 0;
            $receivedApprovedRequests = $userId > 0
                ? (clone $baseQuery)
                    ->where('received_by_user_id', $userId)
                    ->where('status', 'approved')
                    ->count()
                : 0;
            $receivedOngoingRequests = $userId > 0
                ? (clone $baseQuery)
                    ->where('received_by_user_id', $userId)
                    ->where('status', 'ongoing')
                    ->count()
                : 0;
        }
        $requestMessages = (clone $chatBaseQuery)->count();

        if ($isSuperAdmin) {
            $receiverStatsQuery = User::query()
                ->select(['id', 'name', 'role', 'department'])
                ->where(function ($query) {
                    // Users who have received requests OR have been assigned requests
                    $query->whereHas('receivedRequests')
                          ->orWhereHas('assignedRequests');
                })
                ->withCount([
                    'receivedRequests as received_open_count' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('received_by_user_id', 'users.id');
                    },
                    'assignedRequests as assigned_open_count' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('assigned_to_user_id', 'users.id')
                              ->whereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    },
                ])
                ->withMax([
                    'receivedRequests as last_received_at',
                ], 'received_at')
                ->withMin([
                    'assignedRequests as first_assigned_at' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    },
                ], 'updated_at')
                ->withMax([
                    'assignedRequests as last_assigned_at' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    },
                ], 'updated_at')
                ->with([
                    'receivedRequests' => function ($query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->select(['id', 'reference_code', 'status', 'received_by_user_id', 'application_system_name']);
                    },
                ])
                ->orderByDesc('received_open_count')
                ->orderBy('name');

            $receiverStats = $receiverStatsQuery->get();

            $receiverSummary = [
                'total' => $receiverStats->count(),
                'received_open' => (int) $receiverStats->sum('received_open_count'),
                'assigned_open' => (int) $receiverStats->sum('assigned_open_count'),
            ];
        }

        $recentRequests = $isSuperAdmin
            ? (clone $baseQuery)->latest()->take(8)->get()
            : (clone $baseQuery)
                ->where(function (Builder $builder) use ($userId): void {
                    $builder
                        ->where('received_by_user_id', $userId)
                        ->orWhere(function (Builder $approvedBuilder) use ($userId): void {
                            $approvedBuilder
                                ->where('status', 'approved')
                                ->where(function (Builder $ownerBuilder) use ($userId): void {
                                    $ownerBuilder
                                        ->where('approved_by_user_id', $userId)
                                        ->orWhere(function (Builder $legacyBuilder) use ($userId): void {
                                            $legacyBuilder
                                                ->whereNull('approved_by_user_id')
                                                ->where('user_id', $userId);
                                        });
                                });
                        });
                })
                ->latest()
                ->take(8)
                ->get();

        $recentChatRequests = (clone $chatBaseQuery)
            ->orderByDesc('contact_chat_requested_at')
            ->orderByDesc('updated_at')
            ->take(8)
            ->get();

        $needsAttentionQuery = ServiceRequest::query();
        
        if ($isSuperAdmin) {
            $needsAttentionQuery->whereIn('status', ['pending', 'checking', 'ongoing']);
        } else {
            $needsAttentionQuery->where(function ($query) use ($userId) {
                // Pending requests with no receiver (available for anyone to pick up)
                $query->where(function ($q) {
                    $q->where('status', 'pending')
                      ->whereNull('received_by_user_id');
                })
                // OR Checking/Ongoing requests assigned to current user
                ->orWhere(function ($q) use ($userId) {
                    $q->whereIn('status', ['checking', 'ongoing'])
                      ->where('received_by_user_id', $userId);
                });
            });
        }

        $needsAttentionRequests = $needsAttentionQuery
            ->orderByRaw('COALESCE(checking_at, pending_at, created_at) asc')
            ->take(5)
            ->get();

        $officeBreakdown = (clone $baseQuery)
            ->get(['office'])
            ->map(fn (ServiceRequest $request): string => trim((string) $request->office) !== ''
                ? (string) preg_replace('/\s+/', ' ', trim((string) $request->office))
                : 'Unspecified')
            ->countBy()
            ->sortDesc()
            ->take(5);

        $requestOffices = (clone $baseQuery)
            ->get(['office'])
            ->map(fn (ServiceRequest $request): string => (string) preg_replace('/\s+/', ' ', trim((string) $request->office)))
            ->filter()
            ->values();

        $officeRegionMap = $requestOffices->isNotEmpty()
            ? Office::query()
                ->whereIn('name', $requestOffices->unique()->all())
                ->get(['name', 'region'])
                ->mapWithKeys(fn (Office $office): array => [
                    strtolower((string) preg_replace('/\s+/', ' ', trim((string) $office->name))) => trim((string) ($office->region ?? '')),
                ])
            : collect();

        $regionBreakdown = $requestOffices
            ->map(function (string $officeName) use ($officeRegionMap): string {
                $region = $officeRegionMap->get(strtolower($officeName), '');

                return $region !== '' ? $region : 'Unmapped';
            })
            ->countBy()
            ->sortDesc()
            ->take(5);

        // Application System Monthly Trends (full year, all systems)
        $applicationSystemTrends = collect();
        
        // Get ALL active application systems from the master list
        $allSystems = \App\Models\ApplicationSystem::where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->push('Others')
            ->unique();

        // Generate monthly data for each system in selected year
        foreach ($allSystems as $systemName) {
            $monthlyData = [];
            
            for ($month = 1; $month <= 12; $month++) {
                $monthStart = \Carbon\Carbon::create($trendsYear, $month, 1)->startOfMonth();
                $monthEnd = \Carbon\Carbon::create($trendsYear, $month, 1)->endOfMonth();
                $monthKey = $monthStart->format('M');
                
                // Count ALL requests for this system (GLOBAL - not scoped)
                $count = ServiceRequest::query()
                    ->where('application_system_name', $systemName)
                    ->whereBetween('created_at', [$monthStart, $monthEnd])
                    ->count();
                
                $monthlyData[$monthKey] = $count;
            }
            
            // Include ALL systems (even those with 0 requests)
            $applicationSystemTrends[$systemName] = $monthlyData;
        }

        // Sort by total requests (descending) - systems with 0 requests will be at the bottom
        $applicationSystemTrends = $applicationSystemTrends->sortByDesc(function ($monthlyData) {
            return array_sum($monthlyData);
        });

        // Generate month labels for display (Jan-Dec)
        $monthLabels = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthLabels[] = \Carbon\Carbon::create($trendsYear, $month, 1)->format('M');
        }

        // Get available years for dropdown
        $requestYears = $this->scopeForDashboard(ServiceRequest::query())
            ->selectRaw('DISTINCT YEAR(created_at) as year')
            ->whereNotNull('created_at')
            ->orderByDesc('year')
            ->pluck('year')
            ->filter();
        
        // Generate year range from earliest request to next year
        $currentYear = now()->year;
        $earliestYear = $requestYears->min() ?? $currentYear;
        $latestYear = max($requestYears->max() ?? $currentYear, $currentYear);
        
        // Include next year for planning purposes
        $availableYears = collect(range($earliestYear, $latestYear + 1))
            ->sortDesc()
            ->values();

        return [
            'totalRequests' => $totalRequests,
            'todayRequests' => $todayRequests,
            'thisWeekRequests' => $thisWeekRequests,
            'uniqueOffices' => $uniqueOffices,
            'pendingRequests' => $pendingRequests,
            'checkingRequests' => $checkingRequests,
            'ongoingRequests' => $ongoingRequests,
            'approvedRequests' => $approvedRequests,
            'unresolvedRequests' => $unresolvedRequests,
            'receivedRequests' => $receivedRequests,
            'receivedCheckingRequests' => $receivedCheckingRequests,
            'receivedOngoingRequests' => $receivedOngoingRequests,
            'receivedApprovedRequests' => $receivedApprovedRequests,
            'requestMessages' => $requestMessages,
            'recentRequests' => $recentRequests,
            'recentChatRequests' => $recentChatRequests,
            'needsAttentionRequests' => $needsAttentionRequests,
            'officeBreakdown' => $officeBreakdown,
            'regionBreakdown' => $regionBreakdown,
            'applicationSystemTrends' => $applicationSystemTrends,
            'monthLabels' => $monthLabels,
            'trendsYear' => $trendsYear,
            'availableYears' => $availableYears,
            'receiverStats' => $receiverStats,
            'receiverSummary' => $receiverSummary,
            'range' => $range,
        ];
    }

    private function scopeForDashboard(Builder $query): Builder
    {
        $user = Auth::user();

        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if (strtoupper((string) $user->department) === 'ADMIN' || strtolower(trim((string) $user->role)) === 'super admin') {
            return $query;
        }

        if ($user->department_status !== 'approved') {
            return $query->whereRaw('1 = 0');
        }

        $userId = (int) $user->id;
        $department = trim((string) ($user->department ?? ''));

        return $query->where(function (Builder $builder) use ($userId, $department): void {
            $builder
                ->where(function (Builder $approvedBuilder) use ($userId): void {
                    $approvedBuilder
                        ->where('status', 'approved')
                        ->where(function (Builder $ownerBuilder) use ($userId): void {
                            $ownerBuilder
                                ->where('approved_by_user_id', $userId)
                                ->orWhere(function (Builder $legacyBuilder) use ($userId): void {
                                    $legacyBuilder
                                        ->whereNull('approved_by_user_id')
                                        ->where('user_id', $userId);
                                });
                        });
                })
                ->orWhere(function (Builder $nonFinalBuilder) use ($userId, $department): void {
                    $nonFinalBuilder
                        ->where('status', '!=', 'approved')
                        ->where(function (Builder $accessBuilder) use ($userId, $department): void {
                            $accessBuilder->where('user_id', $userId);

                            if ($department !== '') {
                                $accessBuilder->orWhere('department_code', $department);
                            }
                        });
                });
        });
    }
}
