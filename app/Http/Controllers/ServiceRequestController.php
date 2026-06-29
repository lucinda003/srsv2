<?php

namespace App\Http\Controllers;

use App\Models\DepartmentCode;
use App\Models\ApplicationSystem;
use App\Models\Office;
use App\Models\ServiceRequest;
use App\Models\ServiceRequestMessage;
use App\Models\User;
use App\Support\EncryptedSignature;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ServiceRequestController extends Controller
{
    public function index(Request $request): View
    {
        $data = $this->buildIndexData($request);

        return view('service-requests.index', $data);
    }

    public function indexAjax(Request $request): JsonResponse
    {
        $data = $this->buildIndexData($request);
        $html = view('service-requests.index-content', $data)->render();

        return response()->json(['html' => $html]);
    }

    private function buildIndexData(Request $request): array
    {
        $statusFilter = trim((string) $request->query('status'));
        $search = trim((string) $request->query('q'));
        $chatRequestFilter = trim((string) $request->query('chat_request'));
        $assignedFilter = trim((string) $request->query('assigned'));
        $receivedFilter = trim((string) $request->query('received'));
        $receiversFilter = trim((string) $request->query('receivers'));
        $authUser = Auth::user();
        $isSuperAdmin = $authUser && strtolower(trim((string) $authUser->role)) === 'super admin';
        $isReceiversView = $receiversFilter === 'all';

        if ($isReceiversView && !$isSuperAdmin) {
            abort(403);
        }

        // Show all requests - no department filtering
        $serviceRequestsQuery = ServiceRequest::query()
            ->with(['assignedByUser', 'assignedUser', 'approvedByUser'])
            ->latest();

        if ($receivedFilter === 'me' && $authUser) {
            $serviceRequestsQuery
                ->where('received_by_user_id', $authUser->id)
                ->whereIn('status', ['pending', 'checking', 'ongoing']);
        } elseif ($assignedFilter === 'me' && $authUser) {
            if ($isSuperAdmin) {
                $serviceRequestsQuery
                    ->whereNotNull('assigned_by_user_id')
                    ->where(function (Builder $builder): void {
                        $builder
                            ->whereNull('received_by_user_id')
                            ->orWhereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    })
                    ->whereIn('status', ['pending', 'checking', 'ongoing']);
            } else {
                $serviceRequestsQuery
                    ->where('assigned_to_user_id', $authUser->id)
                    ->whereNotNull('assigned_by_user_id')
                    ->where(function (Builder $builder): void {
                        $builder
                            ->whereNull('received_by_user_id')
                            ->orWhereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    })
                    ->whereIn('status', ['pending', 'checking', 'ongoing']);
            }
        } elseif ($statusFilter === 'archived') {
            $serviceRequestsQuery->whereIn('status', ['approved']);
            if (!$isSuperAdmin) {
                if ($authUser) {
                    $serviceRequestsQuery->where(function (Builder $builder) use ($authUser): void {
                        $userId = (int) $authUser->id;
                        $builder
                            ->where('assigned_to_user_id', $userId)
                            ->orWhere('assigned_by_user_id', $userId)
                            ->orWhere('received_by_user_id', $userId)
                            ->orWhere('approved_by_user_id', $userId)
                            ->orWhere('user_id', $userId);
                    });
                } else {
                    // Public users don't see archived
                    $serviceRequestsQuery->whereRaw('1 = 0');
                }
            }
        } elseif (in_array($statusFilter, ['pending', 'checking', 'approved', 'ongoing'], true)) {
            $serviceRequestsQuery->where('status', $statusFilter);
        } else {
            $statusFilter = '';
            $serviceRequestsQuery
                ->whereIn('status', ['pending', 'checking'])
                ->whereNull('received_by_user_id');
        }

        if ($search !== '') {
            $serviceRequestsQuery->where(function (Builder $builder) use ($search): void {
                $like = '%' . $this->escapeLikeSearch($search) . '%';

                $builder
                    ->where('reference_code', 'like', $like)
                    ->orWhere('contact_last_name', 'like', $like)
                    ->orWhere('contact_first_name', 'like', $like)
                    ->orWhere('office', 'like', $like)
                    ->orWhere('application_system_name', 'like', $like)
                    ->orWhere('request_category', 'like', $like)
                    ->orWhere('status', 'like', $like);
            });
        }

        if (in_array($chatRequestFilter, ['pending', 'accepted', 'rejected'], true)) {
            $serviceRequestsQuery->where('contact_chat_status', $chatRequestFilter);
        } else {
            $chatRequestFilter = '';
        }

        $serviceRequests = $serviceRequestsQuery
            ->paginate(15)
            ->withQueryString();

        $assignableUsers = $authUser 
            ? User::whereIn('role', ['admin', 'supervisor', 'technical support'])
                ->where('id', '!=', $authUser->id)
                ->orderBy('name')
                ->get()
            : collect();

        $receiverStats = collect();
        if ($isSuperAdmin) {
            $receiverStatsQuery = User::query()
                ->select(['id', 'name', 'role', 'department'])
                ->where(function ($query) {
                    $query->whereHas('receivedRequests')
                          ->orWhereHas('assignedRequests');
                })
                ->with([
                    'receivedRequests' => function ($query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->select(['id', 'reference_code', 'status', 'received_by_user_id', 'application_system_name', 'received_at', 'assigned_to_user_id', 'assigned_by_user_id', 'ongoing_at', 'checking_at'])
                              ->with(['assignedByUser:id,name', 'assignedUser:id,name']);
                    },
                ])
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
                    'receivedRequests as last_received_at'
                ], 'received_at')
                ->withMax([
                    'receivedRequests as last_action_taken_at' => function (Builder $query): void {
                        $query->where('status', 'approved');
                    }
                ], 'approved_at')
                ->withMin([
                    'assignedRequests as first_assigned_at' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    }
                ], 'updated_at')
                ->withMax([
                    'assignedRequests as last_assigned_at' => function (Builder $query): void {
                        $query->whereIn('status', ['pending', 'checking', 'ongoing'])
                              ->whereColumn('assigned_to_user_id', '!=', 'received_by_user_id');
                    }
                ], 'updated_at')
                ->orderByDesc('received_open_count')
                ->orderBy('name');

            if ($isReceiversView && $search !== '') {
                $receiverStatsQuery->where(function (Builder $builder) use ($search): void {
                    $like = '%' . $this->escapeLikeSearch($search) . '%';

                    $builder
                        ->where('name', 'like', $like)
                        ->orWhere('role', 'like', $like)
                        ->orWhere('department', 'like', $like);
                });
            }

            $receiverStats = $receiverStatsQuery->get();
        }

        return [
            'serviceRequests' => $serviceRequests,
            'statusFilter' => $statusFilter,
            'search' => $search,
            'chatRequestFilter' => $chatRequestFilter,
            'assignedFilter' => $assignedFilter,
            'receivedFilter' => $receivedFilter,
            'receiversFilter' => $receiversFilter,
            'assignableUsers' => $assignableUsers,
            'isSuperAdmin' => $isSuperAdmin,
            'receiverStats' => $receiverStats,
        ];
    }

    public function chatRequests(Request $request): View
    {
        $chatStatus = strtolower(trim((string) $request->query('chat_status', 'pending')));
        $search = trim((string) $request->query('q'));
        $isSuperAdmin = strtolower(trim((string) Auth::user()?->role)) === 'super admin';

        $chatRequestsQuery = $this->scopeForUser(ServiceRequest::query())
            ->whereNotNull('contact_chat_status')
            ->latest('contact_chat_requested_at')
            ->latest();

        if (!$isSuperAdmin) {
            $userId = (int) Auth::id();
            $chatRequestsQuery->where(function (Builder $builder) use ($userId): void {
                $builder
                    ->where('user_id', $userId)
                    ->orWhere('assigned_to_user_id', $userId)
                    ->orWhere('assigned_by_user_id', $userId)
                    ->orWhere('received_by_user_id', $userId)
                    ->orWhere('approved_by_user_id', $userId);
            });
        }

        if (in_array($chatStatus, ['pending', 'accepted', 'rejected'], true)) {
            $chatRequestsQuery->where('contact_chat_status', $chatStatus);
        } else {
            $chatStatus = 'all';
        }

        if ($search !== '') {
            $chatRequestsQuery->where(function (Builder $builder) use ($search): void {
                $like = '%' . $this->escapeLikeSearch($search) . '%';

                $builder
                    ->where('reference_code', 'like', $like)
                    ->orWhere('contact_last_name', 'like', $like)
                    ->orWhere('contact_first_name', 'like', $like)
                    ->orWhere('office', 'like', $like)
                    ->orWhere('application_system_name', 'like', $like)
                    ->orWhere('contact_chat_status', 'like', $like);
            });
        }

        $chatRequests = $chatRequestsQuery
            ->paginate(12)
            ->withQueryString();

        return view('service-requests.chat-requests', [
            'chatRequests' => $chatRequests,
            'chatStatus' => $chatStatus,
            'search' => $search,
        ]);
    }

    public function chatRequestsAjax(Request $request): JsonResponse
    {
        $chatStatus = strtolower(trim((string) $request->query('chat_status', 'pending')));
        $search = trim((string) $request->query('q'));
        $isSuperAdmin = strtolower(trim((string) Auth::user()?->role)) === 'super admin';

        $chatRequestsQuery = $this->scopeForUser(ServiceRequest::query())
            ->whereNotNull('contact_chat_status')
            ->latest('contact_chat_requested_at')
            ->latest();

        if (!$isSuperAdmin) {
            $userId = (int) Auth::id();
            $chatRequestsQuery->where(function (Builder $builder) use ($userId): void {
                $builder
                    ->where('user_id', $userId)
                    ->orWhere('assigned_to_user_id', $userId)
                    ->orWhere('assigned_by_user_id', $userId)
                    ->orWhere('received_by_user_id', $userId)
                    ->orWhere('approved_by_user_id', $userId);
            });
        }

        if (in_array($chatStatus, ['pending', 'accepted', 'rejected'], true)) {
            $chatRequestsQuery->where('contact_chat_status', $chatStatus);
        } else {
            $chatStatus = 'all';
        }

        if ($search !== '') {
            $chatRequestsQuery->where(function (Builder $builder) use ($search): void {
                $like = '%' . $this->escapeLikeSearch($search) . '%';

                $builder
                    ->where('reference_code', 'like', $like)
                    ->orWhere('contact_last_name', 'like', $like)
                    ->orWhere('contact_first_name', 'like', $like)
                    ->orWhere('office', 'like', $like)
                    ->orWhere('application_system_name', 'like', $like)
                    ->orWhere('contact_chat_status', 'like', $like);
            });
        }

        $chatRequests = $chatRequestsQuery
            ->paginate(12)
            ->withQueryString();

        $html = view('service-requests.chat-requests-content', [
            'chatRequests' => $chatRequests,
            'chatStatus' => $chatStatus,
            'search' => $search,
        ])->render();

        return response()->json(['html' => $html]);
    }

    public function create(): View
    {
        // Only generate new token if there isn't one already (for validation error redirects)
        $submissionToken = session()->get('service_request_submission_token');
        if (!$submissionToken) {
            $submissionToken = (string) Str::uuid();
            session()->put('service_request_submission_token', $submissionToken);
        }

        $officeData = $this->officeLookupData();

        $departmentOptions = [];
        $authUser = Auth::user();

        if ($authUser === null) {
            // Guest/unauthenticated users see all departments
            $departmentOptions = $this->approvedDepartmentOptions(true);
        } elseif ($this->isAdmin()) {
            // Admin users see all departments
            $departmentOptions = $this->approvedDepartmentOptions(true);
        } else {
            // Non-admin logged-in users see only their own department
            $userDepartment = trim((string) ($authUser->department ?? ''));
            if ($userDepartment !== '') {
                $departmentOptions = [$userDepartment];
            }
        }

        return view('service-requests.create', [
            'departmentOptions' => $departmentOptions,
            'officeFilterOptions' => $this->approvedDepartmentOptions(true),
            'regions' => $officeData['regions'],
            'parentOfficeOptions' => $officeData['parentOfficeOptions'],
            'hospitalsByRegion' => $officeData['hospitalsByRegion'],
            'officesByParent' => $officeData['officesByParent'],
            'hospitalOfficeMap' => $officeData['hospitalOfficeMap'],
            'officeRegcodeMap' => $officeData['officeRegcodeMap'],
            'officeParentMap' => $officeData['officeParentMap'],
            'officeOptions' => $officeData['officeOptions'],
            'applicationSystemOptions' => ApplicationSystem::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name')
                ->push('Others')
                ->unique()
                ->values(),
            'submissionToken' => $submissionToken,
        ]);
    }

    private function officeLookupData(): array
    {
        $regions = Office::query()
            ->where('is_active', true)
            ->whereNotNull('regcode')
            ->select('regcode')
            ->distinct()
            ->orderBy('regcode')
            ->pluck('regcode')
            ->map(function ($value) {
                return trim((string) $value);
            })
            ->filter(function ($value) {
                return $value !== '';
            })
            ->values()
            ->all();

        $parentOfficeOptions = Office::query()
            ->where('is_active', true)
            ->whereNotNull('parent_name')
            ->select('parent_name')
            ->distinct()
            ->orderBy('parent_name')
            ->pluck('parent_name')
            ->map(function ($value) {
                $parentName = trim((string) $value);

                return in_array($parentName, ['DOH Central / Inside DOH', 'Attached / Related DOH Agencies'], true)
                    ? 'DOH Offices'
                    : $parentName;
            })
            ->filter(function ($value) {
                return $value !== '';
            })
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'regions' => $regions,
            'parentOfficeOptions' => $parentOfficeOptions,
            'hospitalsByRegion' => [],
            'officesByParent' => [],
            'hospitalOfficeMap' => [],
            'officeRegcodeMap' => [],
            'officeParentMap' => [],
            'officeOptions' => collect(),
        ];
    }

    public function officeSearch(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));
        $parentName = trim((string) $request->query('parent_name', ''));
        $officeType = trim((string) $request->query('office_type', 'all'));
        $officeGroupParents = ['DOH Central / Inside DOH', 'Attached / Related DOH Agencies'];
        $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search);
        $like = '%' . $escapedSearch . '%';
        $prefixLike = $escapedSearch . '%';

        $offices = Office::query()
            ->where('is_active', true)
            ->when($parentName !== '', function (Builder $query) use ($parentName, $officeGroupParents): void {
                if ($parentName === 'DOH Offices') {
                    $query->whereIn('parent_name', $officeGroupParents);
                    return;
                }

                // If the selected parentName is NOT a known region/group parent, handle it as an office filter
                $isOfficeFilter = !in_array($parentName, $officeGroupParents)
                    && !str_starts_with($parentName, 'Region');

                if ($isOfficeFilter) {
                    // Check BOTH regcode (OSEC) AND name (Office of the Secretary)
                    $query->where(function (Builder $builder) use ($parentName): void {
                        $builder->where('regcode', $parentName)
                            ->orWhere('name', 'like', '%' . $parentName . '%');
                    });
                } else {
                    $query->where('parent_name', $parentName);
                }
            })
            ->when($parentName === '' && $officeType === 'offices', function (Builder $query) use ($officeGroupParents): void {
                $query->whereIn('parent_name', $officeGroupParents);
            })
            ->when($parentName === '' && $officeType === 'hospitals', function (Builder $query) use ($officeGroupParents): void {
                $query->where(function (Builder $builder) use ($officeGroupParents): void {
                    $builder
                        ->whereNull('parent_name')
                        ->orWhereNotIn('parent_name', $officeGroupParents);
                });
            })
            ->when($search !== '', function (Builder $query) use ($like): void {
                $query->where(function (Builder $builder) use ($like): void {
                    $builder
                        ->where('name', 'like', $like)
                        ->orWhere('address', 'like', $like)
                        ->orWhere('regcode', 'like', $like)
                        ->orWhere('parent_name', 'like', $like)
                        ->orWhere('facility_type', 'like', $like)
                        ->orWhere('classification', 'like', $like)
                        ->orWhere('region', 'like', $like)
                        ->orWhere('province', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhere('barangay', 'like', $like);
                });
            })
            ->when($search !== '', function (Builder $query) use ($like, $prefixLike): void {
                $query->orderByRaw(
                    'CASE
                        WHEN name LIKE ? THEN 0
                        WHEN name LIKE ? THEN 1
                        WHEN regcode LIKE ? THEN 2
                        WHEN facility_type LIKE ? THEN 3
                        WHEN classification LIKE ? THEN 3
                        WHEN parent_name LIKE ? THEN 4
                        WHEN province LIKE ? THEN 5
                        WHEN city LIKE ? THEN 5
                        WHEN barangay LIKE ? THEN 5
                        WHEN address LIKE ? THEN 6
                        WHEN region LIKE ? THEN 7
                        ELSE 8
                    END',
                    [
                        $prefixLike,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                    ]
                );
            })
            ->when($search === '', function (Builder $query): void {
                $query->orderBy('region');
            })
            ->orderBy('name')
            ->limit(25)
            ->get([
                'id',
                'name',
                'address',
                'regcode',
                'parent_name',
                'facility_type',
                'classification',
                'building',
                'street',
                'region',
                'province',
                'city',
                'barangay',
                'phone',
            ]);

        return response()->json([
            'offices' => $offices->map(function (Office $office): array {
                $name = trim((string) $office->name);
                $facilityType = trim((string) ($office->facility_type ?? ''));
                $address = trim((string) ($office->address ?? ''));
                if ($address === '') {
                    $address = collect([
                        $office->building,
                        $office->street,
                        $office->barangay,
                        $office->city,
                        $office->province,
                        $office->region,
                    ])
                        ->map(fn($value): string => trim((string) $value))
                        ->filter()
                        ->unique()
                        ->implode(', ');
                }

                return [
                    'id' => (int) $office->id,
                    'code' => trim((string) ($office->regcode ?? '')),
                    'name' => $name,
                    'display_name' => (trim((string) ($office->classification ?? '')) !== 'DOH Office' && $facilityType !== '') ? $name . ' • ' . $facilityType : $name,
                    'address' => $address,
                    'regcode' => trim((string) ($office->regcode ?? '')),
                    'parent_name' => trim((string) ($office->parent_name ?? $office->region ?? '')),
                    'facility_type' => $facilityType,
                    'classification' => trim((string) ($office->classification ?? '')),
                    'region' => trim((string) ($office->region ?? '')),
                    'phone' => trim((string) ($office->phone ?? '')),
                ];
            })->values(),
        ]);
    }

    public function track(Request $request): View|RedirectResponse
    {
        $referenceCode = trim((string) $request->query('reference_code'));
        $serviceRequest = null;
        $trackEditUrl = null;
        $chatMessages = collect();
        $chatAccepted = false;
        $chatStatus = null;
        $trackAccessRequired = false;
        $trackAccessGranted = false;
        $trackAccessExpiresAt = null;
        $maskedTrackEmail = null;
        $trackActionUpdates = [];

        if ($referenceCode !== '') {
            $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
            $serviceRequest = ServiceRequest::query()
                ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
                ->first();

            if ($serviceRequest) {
                $trackAccessRequired = $this->requiresTrackVerification($serviceRequest);
                if ($trackAccessRequired) {
                    $trackAccessExpiresAt = $this->trackAccessExpiresAt($request, $serviceRequest);
                    $trackAccessGranted = $trackAccessExpiresAt !== null;
                } else {
                    $trackAccessGranted = true;
                }
                $maskedTrackEmail = $trackAccessRequired
                    ? $this->maskedTrackEmail((string) ($serviceRequest->email_address ?? ''))
                    : null;

                if ($trackAccessGranted) {
                    $trackEditUrl = URL::temporarySignedRoute(
                        'service-requests.track.edit',
                        now()->addMinutes(30),
                        ['referenceCode' => $serviceRequest->reference_code]
                    );

                    $chatAccepted = $this->isChatAccepted($serviceRequest);
                    $chatStatus = strtolower((string) ($serviceRequest->contact_chat_status ?? ''));
                    $chatMessages = $chatAccepted ? $this->chatMessagesFor($serviceRequest) : collect();
                    $trackActionUpdates = $this->trackActionUpdatesData($serviceRequest);
                }
            }
        }

        return view('service-requests.track', [
            'referenceCode' => $referenceCode,
            'serviceRequest' => $serviceRequest,
            'trackEditUrl' => $trackEditUrl,
            'chatMessages' => $chatMessages,
            'chatAccepted' => $chatAccepted,
            'chatStatus' => $chatStatus,
            'trackAccessRequired' => $trackAccessRequired,
            'trackAccessGranted' => $trackAccessGranted,
            'trackAccessExpiresAt' => $trackAccessExpiresAt,
            'maskedTrackEmail' => $maskedTrackEmail,
            'trackActionUpdates' => $trackActionUpdates,
        ]);
    }

    public function sendTrackAccessCode(Request $request, string $referenceCode): RedirectResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if (!$this->requiresTrackVerification($serviceRequest)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ]);
        }

        if ($this->hasTrackAccess($request, $serviceRequest)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ]);
        }

        $lockKey = $this->trackAccessLockCacheKey($normalizedReferenceCode);
        if (Cache::has($lockKey)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Too many invalid attempts. Please request again after 15 minutes.',
                    ]);
        }

        $cooldownKey = $this->trackAccessCooldownCacheKey($normalizedReferenceCode);
        if (Cache::has($cooldownKey)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->with('status', 'Verification code already sent. Please wait a moment before requesting another one.');
        }

        $recipientEmail = $this->normalizeTrackEmail((string) ($serviceRequest->email_address ?? ''));
        if ($recipientEmail === '') {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'No email is linked to this request yet. Please contact support to verify ownership and add an email address.',
                    ]);
        }

        $verificationCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(8);

        Cache::put($this->trackAccessCodeCacheKey($normalizedReferenceCode), [
            'code_hash' => $this->hashTrackAccessCode($verificationCode),
            'attempts' => 0,
            'expires_at' => $expiresAt->timestamp,
        ], $expiresAt);
        Cache::put($cooldownKey, true, now()->addSeconds(60));

        try {
            Mail::raw(
                "Your DOH track request verification code is {$verificationCode}.\n\nThis code expires in 8 minutes.",
                function ($message) use ($recipientEmail, $serviceRequest): void {
                    $message
                        ->to($recipientEmail)
                        ->subject('DOH Track Request Verification Code - ' . $serviceRequest->reference_code);
                }
            );
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Unable to send verification code right now. Please try again later.',
                    ]);
        }

        return redirect()->route('service-requests.track', [
            'reference_code' => $serviceRequest->reference_code,
        ])->with('status', 'Verification code sent to your registered email.');
    }

    public function verifyTrackAccessCode(Request $request, string $referenceCode): RedirectResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if (!$this->requiresTrackVerification($serviceRequest)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ]);
        }

        $validated = $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        if ($this->hasTrackAccess($request, $serviceRequest)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ]);
        }

        $codeKey = $this->trackAccessCodeCacheKey($normalizedReferenceCode);
        $lockKey = $this->trackAccessLockCacheKey($normalizedReferenceCode);

        if (Cache::has($lockKey)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Too many invalid attempts. Please request a new code later.',
                    ]);
        }

        $payload = Cache::get($codeKey);
        if (!is_array($payload)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Verification code is invalid or expired. Please request a new code.',
                    ]);
        }

        $expiresAt = (int) ($payload['expires_at'] ?? 0);
        if ($expiresAt <= now()->timestamp) {
            Cache::forget($codeKey);

            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Verification code is invalid or expired. Please request a new code.',
                    ]);
        }

        $codeMatches = hash_equals(
            (string) ($payload['code_hash'] ?? ''),
            $this->hashTrackAccessCode((string) $validated['code'])
        );

        if (!$codeMatches) {
            $attempts = ((int) ($payload['attempts'] ?? 0)) + 1;

            if ($attempts >= 5) {
                Cache::forget($codeKey);
                Cache::put($lockKey, true, now()->addMinutes(15));

                return redirect()->route('service-requests.track', [
                    'reference_code' => $serviceRequest->reference_code,
                ])->withErrors([
                            'code' => 'Too many invalid attempts. Please request a new code after 15 minutes.',
                        ]);
            }

            $payload['attempts'] = $attempts;
            Cache::put($codeKey, $payload, now()->addSeconds(max(1, $expiresAt - now()->timestamp)));

            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'code' => 'Verification code is invalid or expired. Please try again.',
                    ]);
        }

        Cache::forget($codeKey);
        Cache::forget($lockKey);

        $this->grantTrackAccess($request, $serviceRequest);

        return redirect()->route('service-requests.track', [
            'reference_code' => $serviceRequest->reference_code,
        ])->with('status', 'Email verification successful. You can now proceed.');
    }

    public function sendTrackEditLink(Request $request, string $referenceCode): RedirectResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', 'Please verify your email code first before requesting an edit link.');
        }

        $recipientEmail = trim((string) ($serviceRequest->email_address ?? ''));
        if ($recipientEmail === '') {
            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', 'No email address found for this request. Please contact support to update your email.');
        }

        $trackEditUrl = URL::temporarySignedRoute(
            'service-requests.track.edit',
            now()->addMinutes(30),
            ['referenceCode' => $serviceRequest->reference_code]
        );

        $statusMessage = 'Edit link has been sent to your email.';

        try {
            Mail::raw(
                "Your DOH service request edit link is below:\n\n{$trackEditUrl}\n\nThis link expires in 30 minutes.",
                function ($message) use ($recipientEmail, $serviceRequest): void {
                    $message
                        ->to($recipientEmail)
                        ->subject('DOH Service Request Edit Link - ' . $serviceRequest->reference_code);
                }
            );
        } catch (\Throwable $exception) {
            report($exception);
            $statusMessage = 'Unable to send edit link right now. Please try again later.';
        }

        return redirect()
            ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
            ->with('status', $statusMessage);
    }

    public function requestTrackChat(Request $request, string $referenceCode): RedirectResponse|JsonResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            $statusMessage = 'Please verify your email code first before requesting chat access.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $statusMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', $statusMessage);
        }

        if ($this->isChatLockedForStatus((string) $serviceRequest->status)) {
            $statusMessage = 'Request chat is unavailable once the request is approved.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $statusMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', $statusMessage);
        }

        $chatStatus = strtolower((string) ($serviceRequest->contact_chat_status ?? ''));
        $statusMessage = 'Chat request sent. Please wait for admin approval.';

        if ($chatStatus === 'accepted') {
            $statusMessage = 'Chat request already accepted by admin.';
        } elseif ($chatStatus === 'pending') {
            $statusMessage = 'Chat request already sent. Please wait for admin approval.';
        } else {
            $serviceRequest->update([
                'contact_chat_status' => 'pending',
                'contact_chat_requested_at' => now(),
                'contact_chat_decided_at' => null,
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => strtolower((string) ($serviceRequest->fresh()->contact_chat_status ?? $chatStatus)),
                'message' => $statusMessage,
            ]);
        }

        return redirect()
            ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
            ->with('status', $statusMessage);
    }

    public function postTrackMessage(Request $request, string $referenceCode): RedirectResponse|JsonResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            $errorMessage = 'Please verify your email code first before sending messages.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $errorMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', $errorMessage);
        }

        if ($this->isChatLockedForStatus((string) $serviceRequest->status)) {
            $errorMessage = 'Chat is unavailable once the request is approved.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $errorMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', $errorMessage);
        }

        if (!$this->isChatAccepted($serviceRequest)) {
            $errorMessage = 'Chat is hidden until admin accepts your request.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $errorMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', $errorMessage);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
            'attachment' => ['nullable', 'image', 'max:5120'],
        ]);

        $message = trim((string) ($validated['message'] ?? ''));
        $attachmentFile = $request->file('attachment');

        if ($message === '' && $attachmentFile === null) {
            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->withErrors(['message' => 'Message cannot be empty.'])
                ->withInput();
        }

        $attachmentPath = $attachmentFile !== null
            ? $attachmentFile->store('service-request-chat-attachments', 'public')
            : null;

        ServiceRequestMessage::create([
            'service_request_id' => $serviceRequest->id,
            'sender_user_id' => null,
            'sender_type' => 'requestor',
            'message' => $message,
            'attachment_path' => $attachmentPath,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'messages' => $this->serializedChatMessages($this->chatMessagesFor($serviceRequest)),
            ]);
        }

        return redirect()
            ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
            ->with('status', 'Message sent to admin personnel.');
    }

    public function trackMessages(Request $request, string $referenceCode): JsonResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            return response()->json([
                'message' => 'Please verify your email code first before accessing chat.',
            ], 403);
        }

        if ($this->isChatLockedForStatus((string) $serviceRequest->status)) {
            return response()->json([
                'chat_status' => null,
                'chat_accepted' => false,
                'messages' => [],
            ]);
        }

        $chatStatus = strtolower((string) ($serviceRequest->contact_chat_status ?? ''));
        $chatAccepted = $this->isChatAccepted($serviceRequest);

        return response()->json([
            'chat_status' => $chatStatus !== '' ? $chatStatus : null,
            'chat_accepted' => $chatAccepted,
            'messages' => $chatAccepted
                ? $this->serializedChatMessages($this->chatMessagesFor($serviceRequest))
                : [],
        ]);
    }

    public function trackActivity(Request $request, string $referenceCode): JsonResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            return response()->json([
                'message' => 'Please verify your email code first before tracking this request.',
            ], 403);
        }

        return response()->json([
            'updated_at' => $serviceRequest->updated_at?->toIso8601String(),
            'status_html' => view('service-requests.partials.track-status-summary', [
                'serviceRequest' => $serviceRequest,
            ])->render(),
            'html' => view('service-requests.partials.track-activity', [
                'actionUpdates' => $this->trackActionUpdatesData($serviceRequest),
            ])->render(),
        ]);
    }

    public function postAdminMessage(Request $request, ServiceRequest $serviceRequest): RedirectResponse|JsonResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        if (!$this->isChatAccepted($serviceRequest)) {
            $chatStatus = strtolower((string) ($serviceRequest->contact_chat_status ?? ''));
            $errorMessage = $chatStatus === 'pending'
                ? 'Chat request is pending. Accept it first before replying.'
                : 'Chat is disabled. Wait for the requestor to request chat again.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $errorMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.edit', $serviceRequest)
                ->with('status', $errorMessage);
        }

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
            'attachment' => ['nullable', 'image', 'max:5120'],
        ]);

        $message = trim((string) ($validated['message'] ?? ''));
        $attachmentFile = $request->file('attachment');

        if ($message === '' && $attachmentFile === null) {
            return redirect()
                ->route('service-requests.edit', $serviceRequest)
                ->withErrors(['message' => 'Message cannot be empty.'])
                ->withInput();
        }

        $attachmentPath = $attachmentFile !== null
            ? $attachmentFile->store('service-request-chat-attachments', 'public')
            : null;

        ServiceRequestMessage::create([
            'service_request_id' => $serviceRequest->id,
            'sender_user_id' => Auth::id(),
            'sender_type' => 'admin',
            'message' => $message,
            'attachment_path' => $attachmentPath,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'messages' => $this->serializedChatMessages($this->chatMessagesFor($serviceRequest, 150)),
            ]);
        }

        return redirect()
            ->route('service-requests.edit', $serviceRequest)
            ->with('status', 'Message sent to requestor.');
    }

    public function adminMessages(ServiceRequest $serviceRequest): JsonResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        $chatStatus = strtolower((string) ($serviceRequest->contact_chat_status ?? ''));
        $chatAccepted = $this->isChatAccepted($serviceRequest);

        return response()->json([
            'chat_status' => $chatStatus !== '' ? $chatStatus : null,
            'chat_accepted' => $chatAccepted,
            'messages' => $chatAccepted
                ? $this->serializedChatMessages($this->chatMessagesFor($serviceRequest, 150))
                : [],
        ]);
    }

    public function assign(Request $request, ServiceRequest $serviceRequest): RedirectResponse|JsonResponse
    {
        // Only admin, supervisor, technical support can assign
        $user = Auth::user();
        abort_if(!$user, 401);
        
        $userRole = $user->role ?? '';
        $userId = (int) $user->id;
        $assignedToUserId = (int) ($serviceRequest->assigned_to_user_id ?? 0);
        $isCurrentHandler = $assignedToUserId === $userId
            || ($assignedToUserId === 0 && (int) ($serviceRequest->received_by_user_id ?? 0) === $userId);

        abort_unless(in_array($userRole, ['admin', 'supervisor', 'technical support'], true), 403);
        abort_unless($this->canAccess($serviceRequest), 403);
        abort_unless($isCurrentHandler, 403);
        abort_unless(in_array((string) $serviceRequest->status, ['pending', 'checking', 'ongoing'], true), 422);

        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'exists:users,id'],
        ]);

        $assignee = User::query()->find((int) $validated['assigned_to_user_id']);
        $updates = [
            'assigned_to_user_id' => $validated['assigned_to_user_id'],
            'assigned_by_user_id' => $userId,
            // DO NOT update received_by_user_id - keep the original receiver
            // DO NOT update received_at - keep the original receive timestamp
        ];

        if ($this->isSupervisorUser($assignee) && blank($serviceRequest->noted_by_name)) {
            $updates['noted_by_name'] = (string) $assignee->name;
        }

        $serviceRequest->update($updates);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Request assigned successfully.',
            ]);
        }

        return back()->with('status', 'Request assigned successfully.');
    }

    public function receive(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);
        abort_unless(in_array((string) $serviceRequest->status, ['pending', 'checking'], true), 422);
        abort_if(filled($serviceRequest->received_by_user_id), 422);

        $now = now();
        $updates = [
            'received_by_user_id' => Auth::id(),
            'received_at' => $now,
            'assigned_to_user_id' => Auth::id(),
            'assigned_by_user_id' => null,
        ];

        if (blank($serviceRequest->time_received)) {
            $updates['time_received'] = $now->format('H:i');
        }

        if (blank($serviceRequest->kmits_date)) {
            $updates['kmits_date'] = $now->toDateString();
        }

        $actionLogs = is_array($serviceRequest->action_logs) ? $serviceRequest->action_logs : [];
        $firstLog = is_array($actionLogs[0] ?? null) ? $actionLogs[0] : [];

        if (blank($firstLog['date'] ?? null)) {
            $firstLog['date'] = $now->toDateString();
        }

        if (blank($firstLog['time'] ?? null)) {
            $firstLog['time'] = $now->format('H:i');
        }

        if (filled($firstLog['date'] ?? null) || filled($firstLog['time'] ?? null)) {
            $actionLogs[0] = $firstLog;
            $updates['action_logs'] = $actionLogs;
        }

        if ($this->isSupervisorUser(Auth::user()) && blank($serviceRequest->noted_by_name)) {
            $updates['noted_by_name'] = (string) Auth::user()?->name;
        }

        $serviceRequest->update($updates);

        return redirect()
            ->route('service-requests.index', ['received' => 'me'])
            ->with('status', 'Request received successfully.');
    }

    public function adminChatNotifications(): JsonResponse
    {
        $isSuperAdmin = strtolower(trim((string) Auth::user()?->role)) === 'super admin';
        $pendingRequestsQuery = $this->scopeForUser(ServiceRequest::query())
            ->where('contact_chat_status', 'pending')
            ->orderByDesc('contact_chat_requested_at')
            ->orderByDesc('updated_at')
            ->limit(25);

        if (!$isSuperAdmin) {
            $userId = (int) Auth::id();
            $pendingRequestsQuery->where(function (Builder $builder) use ($userId): void {
                $builder
                    ->where('user_id', $userId)
                    ->orWhere('assigned_to_user_id', $userId)
                    ->orWhere('assigned_by_user_id', $userId)
                    ->orWhere('received_by_user_id', $userId)
                    ->orWhere('approved_by_user_id', $userId);
            });
        }

        $pendingRequests = $pendingRequestsQuery
            ->get(['id', 'reference_code', 'contact_chat_requested_at', 'updated_at']);

        $notifications = $pendingRequests
            ->map(function (ServiceRequest $serviceRequest): array {
                $requestedAt = $serviceRequest->contact_chat_requested_at ?? $serviceRequest->updated_at;

                return [
                    'key' => 'chat-request-' . (int) $serviceRequest->id . '-' . ($requestedAt?->timestamp ?? 0),
                    'title' => 'Chat Request',
                    'reference_code' => (string) $serviceRequest->reference_code,
                    'message' => (string) $serviceRequest->reference_code . ' send a request chat',
                    'requested_at_label' => $requestedAt?->format('M j, Y g:i A') ?? '',
                    'requested_at_unix' => $requestedAt?->timestamp,
                    'edit_url' => route('service-requests.edit', ['serviceRequest' => $serviceRequest->id]),
                ];
            })
            ->values()
            ->all();

        $assignedNotifications = ServiceRequest::query()
            ->with('assignedByUser')
            ->where('assigned_to_user_id', Auth::id())
            ->whereNotNull('assigned_by_user_id')
            ->whereIn('status', ['pending', 'checking', 'ongoing'])
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get(['id', 'reference_code', 'status', 'assigned_by_user_id', 'assigned_to_user_id', 'updated_at'])
            ->map(function (ServiceRequest $serviceRequest): array {
                $assignedAt = $serviceRequest->updated_at;
                $assignedBy = $serviceRequest->assignedByUser?->name;
                $message = (string) $serviceRequest->reference_code . ' has been assigned to you';

                if (filled($assignedBy)) {
                    $message .= ' by ' . $assignedBy;
                }

                return [
                    'key' => 'assigned-request-' . (int) $serviceRequest->id . '-' . (int) ($serviceRequest->assigned_by_user_id ?? 0) . '-' . (int) ($serviceRequest->assigned_to_user_id ?? 0),
                    'title' => 'Request Assigned',
                    'reference_code' => (string) $serviceRequest->reference_code,
                    'message' => $message,
                    'requested_at_label' => $assignedAt?->format('M j, Y g:i A') ?? '',
                    'requested_at_unix' => $assignedAt?->timestamp,
                    'edit_url' => route('service-requests.edit', ['serviceRequest' => $serviceRequest->id]),
                ];
            })
            ->values()
            ->all();

        $notifications = collect($notifications)
            ->merge($assignedNotifications)
            ->sortByDesc(fn(array $notification): int => (int) ($notification['requested_at_unix'] ?? 0))
            ->take(25)
            ->values()
            ->all();

        return response()->json([
            'notifications' => $notifications,
        ]);
    }

    public function decideChatRequest(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        $validated = $request->validate([
            'decision' => ['required', 'in:accepted,rejected'],
        ]);

        $serviceRequest->update([
            'contact_chat_status' => $validated['decision'],
            'contact_chat_decided_at' => now(),
            'contact_chat_requested_at' => $serviceRequest->contact_chat_requested_at ?? now(),
        ]);

        if ($validated['decision'] === 'rejected') {
            $this->deleteChatMessagesWithAttachments($serviceRequest);
        }

        $statusMessage = $validated['decision'] === 'accepted'
            ? 'Chat request accepted. Messaging is now available.'
            : 'Chat request declined.';

        return redirect()
            ->route('service-requests.edit', $serviceRequest)
            ->with('status', $statusMessage);
    }

    public function toggleAdminChat(Request $request, ServiceRequest $serviceRequest): RedirectResponse|JsonResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        if ($this->isChatLockedForStatus((string) $serviceRequest->status)) {
            $statusMessage = 'Request chat is unavailable once the request is approved.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $statusMessage,
                ], 403);
            }

            return redirect()
                ->route('service-requests.edit', $serviceRequest)
                ->with('status', $statusMessage);
        }

        $enabled = filter_var($request->input('enabled', false), FILTER_VALIDATE_BOOLEAN);

        if ($enabled) {
            $serviceRequest->update([
                'contact_chat_status' => 'accepted',
                'contact_chat_requested_at' => $serviceRequest->contact_chat_requested_at ?? now(),
                'contact_chat_decided_at' => now(),
            ]);

            $statusMessage = 'Chat enabled for this request.';
            $nextStatus = 'accepted';
        } else {
            $serviceRequest->update([
                'contact_chat_status' => null,
                'contact_chat_requested_at' => null,
                'contact_chat_decided_at' => now(),
            ]);

            $this->deleteChatMessagesWithAttachments($serviceRequest);

            $statusMessage = 'Chat turned off and chat history cleared.';
            $nextStatus = null;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => $nextStatus,
                'message' => $statusMessage,
            ]);
        }

        return redirect()
            ->route('service-requests.edit', $serviceRequest)
            ->with('status', $statusMessage);
    }

    public function trackView(Request $request, string $referenceCode): View|RedirectResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
            return redirect()
                ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
                ->with('status', 'Please verify your email code first before printing your request details.');
        }

        return view('service-requests.print', [
            'serviceRequest' => $serviceRequest,
            'signatureViewToken' => $this->issueSignatureViewToken($request, $serviceRequest),
        ]);
    }

    public function trackEdit(string $referenceCode): View
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        $signedUpdateUrl = URL::temporarySignedRoute(
            'service-requests.track.update',
            now()->addMinutes(30),
            ['referenceCode' => $serviceRequest->reference_code]
        );

        $officeData = $this->officeLookupData();

        return view('service-requests.track-edit', [
            'serviceRequest' => $serviceRequest,
            'signedUpdateUrl' => $signedUpdateUrl,
            'regions' => $officeData['regions'],
            'parentOfficeOptions' => $officeData['parentOfficeOptions'],
            'hospitalsByRegion' => $officeData['hospitalsByRegion'],
            'officesByParent' => $officeData['officesByParent'],
            'hospitalOfficeMap' => $officeData['hospitalOfficeMap'],
            'officeRegcodeMap' => $officeData['officeRegcodeMap'],
            'officeParentMap' => $officeData['officeParentMap'],
            'officeOptions' => $officeData['officeOptions'],
        ]);
    }

    public function trackUpdate(Request $request, string $referenceCode): RedirectResponse
    {
        $normalizedReferenceCode = $this->normalizeReferenceCode($referenceCode);
        $serviceRequest = ServiceRequest::query()
            ->whereRaw('REPLACE(UPPER(reference_code), ?, ?) = ?', ['-', '', $normalizedReferenceCode])
            ->firstOrFail();

        abort_unless($serviceRequest->status === 'pending', 403, 'You cannot edit a request that is already being checked or completed.');

        $validated = $this->validatedData($request, $serviceRequest);

        if ($this->hasDescriptionPhotosColumn()) {
            $validated['description_photos'] = $this->storeDescriptionPhotos(
                $request,
                $serviceRequest->description_photos
            );

            if ($this->hasDescriptionPhotoMetadataColumn()) {
                $validated['description_photo_metadata'] = $this->buildDescriptionPhotoMetadata(
                    $validated['description_photos']
                );
            }
        }

        $validated['approved_by_signature'] = $this->storeApprovedSignature(
            $request,
            (string) ($serviceRequest->approved_by_signature ?? '')
        );

        if ($this->hasApprovedSignatureMetadataColumn()) {
            $validated['approved_signature_metadata'] = $this->buildApprovedSignatureMetadata(
                (string) ($validated['approved_by_signature'] ?? '')
            );
        }

        // Keep immutable ownership/scoping fields unchanged for track-based edits.
        $validated['department_code'] = (string) $serviceRequest->department_code;
        $validated['user_id'] = $serviceRequest->user_id;
        $validated['reference_code'] = (string) $serviceRequest->reference_code;
        $validated['status'] = (string) $serviceRequest->status;

        $serviceRequest->update($validated);

        return redirect()
            ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
            ->with('status', 'Request updated successfully. You can now print the updated form.');
    }

    public function store(Request $request): RedirectResponse
    {
        $submittedToken = trim((string) $request->input('submission_token'));
        $sessionToken = trim((string) $request->session()->get('service_request_submission_token', ''));

        if ($submittedToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
            return redirect()
                ->route('service-requests.create')
                ->withErrors(['form' => 'Duplicate or expired submission detected. Please submit once and wait for completion.'])
                ->withInput();
        }

        $validated = $this->validatedData($request);
        if ($this->hasDescriptionPhotosColumn()) {
            $validated['description_photos'] = $this->storeDescriptionPhotos($request);

            if ($this->hasDescriptionPhotoMetadataColumn()) {
                $validated['description_photo_metadata'] = $this->buildDescriptionPhotoMetadata(
                    $validated['description_photos']
                );
            }
        }
        $validated['approved_by_signature'] = $this->storeApprovedSignature($request);

        if ($this->hasApprovedSignatureMetadataColumn()) {
            $validated['approved_signature_metadata'] = $this->buildApprovedSignatureMetadata(
                (string) ($validated['approved_by_signature'] ?? '')
            );
        }

        $authUser = Auth::user();
        if ($authUser && !$this->isAdmin() && $authUser->department_status !== 'approved') {
            return back()
                ->withErrors(['form' => 'Your department is pending admin approval.'])
                ->withInput();
        }

        // Use KMITS as default department if not provided
        $selectedDepartment = trim((string) $request->input('department_code', 'KMITS'));
        
        if ($selectedDepartment === '') {
            $selectedDepartment = 'KMITS';
        }

        // Find an approved user in the selected department to assign the request
        $selectedDepartmentUserQuery = User::query()
            ->where('department', $selectedDepartment)
            ->where('department_status', 'approved')
            ->whereNotNull('department')
            ->whereRaw('TRIM(department) <> ?', ['']);

        if (!$this->isAdmin() && $authUser) {
            $authDepartment = trim((string) ($authUser->department ?? ''));

            if ($authDepartment !== '') {
                $selectedDepartmentUserQuery->where('department', $authDepartment);
            } else {
                $selectedDepartmentUserQuery->whereKey((int) $authUser->id);
            }
        }

        $selectedDepartmentUser = $selectedDepartmentUserQuery->orderBy('name')->first();

        if (!$selectedDepartmentUser) {
            return back()
                ->withErrors(['form' => 'No approved personnel found in the selected department.'])
                ->withInput();
        }

        $validated['department_code'] = $selectedDepartment;

        $serviceRequest = DB::transaction(function () use ($validated, $selectedDepartmentUser): ServiceRequest {
            $payload = $validated;

            $payload['reference_code'] = $this->generateReferenceCode(
                $payload['department_code'],
                $payload['request_date']
            );
            $payload['status'] = 'pending';
            $payload['pending_at'] = now();
            $payload['user_id'] = (int) $selectedDepartmentUser->id;

            return ServiceRequest::create($payload);
        });

        // Remove token after successful creation
        $request->session()->forget('service_request_submission_token');

        if ($this->isAdmin()) {
            return redirect()
                ->route('service-requests.edit', $serviceRequest)
                ->with('status', 'Service Request submitted successfully.');
        }

        $signedEmailUrl = URL::temporarySignedRoute(
            'service-requests.capture-email',
            now()->addMinutes(60),
            ['serviceRequest' => $serviceRequest->id]
        );

        return redirect($signedEmailUrl);
    }

    public function captureEmailForm(ServiceRequest $serviceRequest): View|RedirectResponse
    {
        if ($this->normalizeTrackEmail((string) ($serviceRequest->email_address ?? '')) !== '') {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->with('status', 'A contact email is already linked to this request.');
        }

        return view('service-requests.capture-email', [
            'serviceRequest' => $serviceRequest,
            'signedActionUrl' => URL::signedRoute('service-requests.capture-email.store', ['serviceRequest' => $serviceRequest->id]),
        ]);
    }

    public function captureEmailStore(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        $validated = $request->validate([
            'email_address' => ['required', 'string', 'email', 'max:255'],
        ]);

        $normalizedEmail = $this->normalizeTrackEmail((string) $validated['email_address']);
        $existingEmail = $this->normalizeTrackEmail((string) ($serviceRequest->email_address ?? ''));

        if ($existingEmail !== '' && !hash_equals($existingEmail, $normalizedEmail)) {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->withErrors([
                        'email_address' => 'A contact email is already linked to this request. Please contact support to update it.',
                    ]);
        }

        if ($existingEmail !== '') {
            return redirect()->route('service-requests.track', [
                'reference_code' => $serviceRequest->reference_code,
            ])->with('status', 'Reference code is already linked to this email.');
        }

        $serviceRequest->update([
            'email_address' => $normalizedEmail,
        ]);

        $statusMessage = 'Reference Code saved. Check your email inbox for updates.';

        try {
            $referenceCode = $serviceRequest->reference_code;
            Mail::raw(
                "Your DOH service request reference code is {$referenceCode}.\n\nUse this code to track your request status at the Track Your Request page.",
                function ($message) use ($validated, $referenceCode): void {
                    $message
                        ->to($validated['email_address'])
                        ->subject("DOH Service Request Reference Code: {$referenceCode}");
                }
            );
        } catch (\Throwable $exception) {
            $statusMessage = 'Email saved, but sending failed. You can still track using your reference code.';
        }

        return redirect()
            ->route('service-requests.track', ['reference_code' => $serviceRequest->reference_code])
            ->with('status', $statusMessage);
    }

    public function edit(Request $request, ServiceRequest $serviceRequest): View|RedirectResponse
    {
        if (!$this->canAccess($serviceRequest)) {
            return redirect()
                ->route('service-requests.index')
                ->with('status', 'You do not have access to that service request.');
        }

        $authRole = strtolower(trim((string) Auth::user()?->role));
        $isSuperAdmin = $authRole === 'super admin';
        $userId = (int) Auth::id();
        $assignedToUserId = (int) ($serviceRequest->assigned_to_user_id ?? 0);
        $isAssignedToCurrentUser = $assignedToUserId > 0 && $assignedToUserId === $userId;

        // Allow access if:
        // 1. Super admin, OR
        // 2. Request has been received by someone, OR
        // 3. Request is assigned to current user (even if not yet received)
        if (
            blank($serviceRequest->received_by_user_id)
            && !$isSuperAdmin
            && !$isAssignedToCurrentUser
        ) {
            return redirect()
                ->route('service-requests.index')
                ->with('status', 'You do not have access to that service request.');
        }

        $isReadOnly = $this->isAssignedToOtherUser($serviceRequest);

        if (
            !$isReadOnly
            && !$isSuperAdmin
            && $this->canManageStatus($serviceRequest)
            && $serviceRequest->status === 'pending'
            && $request->query('skip_auto_checking') !== '1'
        ) {
            $serviceRequest->update([
                'status' => 'checking',
                'checking_at' => now(),
                'pending_at' => $serviceRequest->pending_at ?? $serviceRequest->created_at,
            ]);
            $serviceRequest->refresh();
        }

        $currentDepartment = trim((string) Auth::user()?->department);
        $chatMessages = $this->isChatAccepted($serviceRequest)
            ? $this->chatMessagesFor($serviceRequest, 150)
            : collect();

        $assignableUsers = User::whereIn('role', ['admin', 'supervisor', 'technical support'])
            ->where('id', '!=', Auth::id())
            ->orderBy('name')
            ->get();

        $officeData = $this->officeLookupData();

        return view('service-requests.edit', [
            'serviceRequest' => $serviceRequest,
            'departmentOptions' => $this->approvedDepartmentOptions(true, $currentDepartment !== '' ? $currentDepartment : null),
            'chatMessages' => $chatMessages,
            'signatureViewToken' => $this->issueSignatureViewToken($request, $serviceRequest),
            'isReadOnly' => $isReadOnly,
            'listingContext' => $this->listingContextFromRequest($request),
            'assignableUsers' => $assignableUsers,
            'regions' => $officeData['regions'],
            'parentOfficeOptions' => $officeData['parentOfficeOptions'],
            'hospitalsByRegion' => $officeData['hospitalsByRegion'],
            'officesByParent' => $officeData['officesByParent'],
            'hospitalOfficeMap' => $officeData['hospitalOfficeMap'],
            'officeRegcodeMap' => $officeData['officeRegcodeMap'],
            'officeParentMap' => $officeData['officeParentMap'],
            'officeOptions' => $officeData['officeOptions'],
        ]);
    }

    public function update(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        if (
            blank($serviceRequest->received_by_user_id)
            && strtolower(trim((string) Auth::user()?->role)) !== 'super admin'
        ) {
            abort(403, 'Unauthorized access');
        }

        $authUser = Auth::user();
        if (!$this->isAdmin() && $authUser?->department_status !== 'approved') {
            return back()
                ->withErrors(['department_code' => 'Your department is pending admin approval.'])
                ->withInput();
        }

        $role = strtolower(trim((string) ($authUser?->role ?? '')));
        $isModerationEditor = in_array($role, ['admin', 'supervisor', 'technical support'], true);

        $validated = $isModerationEditor
            ? $this->validatedKmitsData($request, $serviceRequest)
            : $this->validatedData($request, $serviceRequest);

        if ($this->hasDescriptionPhotosColumn()) {
            $validated['description_photos'] = $this->storeDescriptionPhotos(
                $request,
                $serviceRequest->description_photos
            );

            if ($this->hasDescriptionPhotoMetadataColumn()) {
                $validated['description_photo_metadata'] = $this->buildDescriptionPhotoMetadata(
                    $validated['description_photos']
                );
            }
        }

        if (!$isModerationEditor) {
            $validated['approved_by_signature'] = $this->storeApprovedSignature(
                $request,
                (string) ($serviceRequest->approved_by_signature ?? '')
            );

            if ($this->hasApprovedSignatureMetadataColumn()) {
                $validated['approved_signature_metadata'] = $this->buildApprovedSignatureMetadata(
                    (string) ($validated['approved_by_signature'] ?? '')
                );
            }
        }

        if ($isModerationEditor && !$this->isSupervisorRole()) {
            unset(
                $validated['noted_by_name'],
                $validated['noted_by_signature'],
                $validated['noted_by_position'],
                $validated['noted_by_date_signed']
            );
        }

        // Keep department stable for non-admin users so requests remain in their scoped view.
        if (!$this->isAdmin()) {
            $validated['department_code'] = (string) $serviceRequest->department_code;
        }

        // Auto-change status to 'ongoing' if action_logs have content (from checking or approved status)
        if ($isModerationEditor && isset($validated['action_logs'])) {
            $actionLogs = is_array($validated['action_logs']) ? $validated['action_logs'] : [];
            $hasFilledActionLog = false;
            
            foreach ($actionLogs as $log) {
                $actionDate = trim((string) ($log['action_date'] ?? ''));
                $actionTime = trim((string) ($log['action_time'] ?? ''));
                $actionTaken = trim((string) ($log['action_taken'] ?? ''));
                $actionOfficer = trim((string) ($log['action_officer'] ?? ''));
                
                if ($actionDate !== '' || $actionTime !== '' || $actionTaken !== '' || $actionOfficer !== '') {
                    $hasFilledActionLog = true;
                    break;
                }
            }
            
            // If has filled action log and status is 'checking' or 'approved', change to 'ongoing'
            if ($hasFilledActionLog && in_array($serviceRequest->status, ['checking', 'approved'], true)) {
                $validated['status'] = 'ongoing';
                $validated['ongoing_at'] = now();
            }
        }

        $serviceRequest->update($validated);

        $routeParams = ['serviceRequest' => $serviceRequest] + $this->listingContextFromRequest($request);

        return redirect()
            ->route('service-requests.edit', $routeParams)
            ->with('status', 'Service Request updated successfully.');
    }

    public function show(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403, 'Unauthorized access');

        return redirect()->route('service-requests.edit', ['serviceRequest' => $serviceRequest] + $this->listingContextFromRequest($request));
    }

    public function approvedSignature(Request $request, ServiceRequest $serviceRequest): Response
    {
        $signaturePath = trim((string) ($serviceRequest->approved_by_signature ?? ''));
        abort_if($signaturePath === '', 404);

        if (Auth::check()) {
            abort_unless($this->canAccess($serviceRequest), 403);
        } else {
            $providedReferenceCode = $this->normalizeReferenceCode((string) $request->query('reference_code'));
            $expectedReferenceCode = $this->normalizeReferenceCode((string) $serviceRequest->reference_code);

            abort_if($providedReferenceCode === '' || $providedReferenceCode !== $expectedReferenceCode, 403);

            if ($this->requiresTrackVerification($serviceRequest) && !$this->hasTrackAccess($request, $serviceRequest)) {
                abort(403);
            }
        }

        abort_unless($this->consumeSignatureViewToken($request, $serviceRequest), 403);

        $decoded = $this->decodeImageDataUri($signaturePath);
        if (!is_array($decoded)) {
            $decoded = EncryptedSignature::readBinaryFromPath($signaturePath);
        }
        abort_unless(is_array($decoded), 404);

        $mime = trim((string) ($decoded['mime'] ?? 'image/png'));
        $binary = (string) ($decoded['binary'] ?? '');
        abort_if($binary === '', 404);

        return response($binary, 200, [
            'Content-Type' => $mime !== '' ? $mime : 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Disposition' => 'inline; filename="signature"',
        ]);
    }

    public function print(Request $request, ServiceRequest $serviceRequest): View
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        return view('service-requests.print', [
            'serviceRequest' => $serviceRequest,
            'signatureViewToken' => $this->issueSignatureViewToken($request, $serviceRequest),
        ]);
    }

    public function savePrintSignature(Request $request, ServiceRequest $serviceRequest): JsonResponse
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        $validated = $request->validate([
            'signature_data' => ['nullable', 'string', 'max:8000000'],
            'target' => ['required', 'regex:/^(action|action_[0-4]|noted)$/'],
            'clear' => ['nullable', 'boolean'],
            'xRatio' => ['nullable', 'numeric'],
            'yRatio' => ['nullable', 'numeric'],
            'scale' => ['nullable', 'numeric'],
        ]);

        $signatureData = trim((string) ($validated['signature_data'] ?? ''));
        $target = (string) $validated['target'];
        $actionRowIndex = 0;
        if (preg_match('/^action_([0-4])$/', $target, $matches) === 1) {
            $actionRowIndex = (int) $matches[1];
            $target = 'action';
        }

        if ($target === 'noted' && !$this->isSupervisorRole()) {
            return response()->json([
                'ok' => false,
                'message' => 'Only supervisors can update the supervisor signature.',
            ], 403);
        }

        $clearRequested = (bool) ($validated['clear'] ?? false);
        $xRatio = $validated['xRatio'] ?? null;
        $yRatio = $validated['yRatio'] ?? null;
        $scale = $validated['scale'] ?? null;

        if (!$clearRequested && $signatureData === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Signature data is required.',
            ], 422);
        }

        $logs = is_array($serviceRequest->action_logs) ? $serviceRequest->action_logs : [];
        $selectedRow = is_array($logs[$actionRowIndex] ?? null) ? $logs[$actionRowIndex] : [
            'date' => null,
            'time' => null,
            'action_date' => null,
            'action_time' => null,
            'action_taken' => null,
            'action_officer' => null,
            'signature' => null,
        ];

        // A row's SIGNATURE slot is locked only when someone has already placed
        // their signature on it (signature_user_id is set). The text-field author
        // (action_user_id) does NOT restrict who can place a signature — that
        // would block the handler from signing row 2, 3, etc. whose text was
        // filled in first by someone else (or by them in a previous save cycle).
        $existingSignatureUserId = (int) ($selectedRow['signature_user_id'] ?? 0);

        if ($target === 'action' && $existingSignatureUserId > 0 && $existingSignatureUserId !== (int) Auth::id()) {
            return response()->json([
                'ok' => false,
                'message' => 'Only the original handler can update this action log row.',
            ], 403);
        }

        if ($target === 'action') {
            if ($clearRequested) {
                $existingSignature = trim((string) ($selectedRow['signature'] ?? ''));
                $existingSignatureUserId = (int) ($selectedRow['signature_user_id'] ?? 0);
                if ($existingSignature !== '' && $existingSignatureUserId !== (int) Auth::id()) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'You can only delete your own signature.',
                    ], 403);
                }

                $this->deleteSignatureFile($existingSignature);

                $selectedRow['signature'] = null;
                $selectedRow['signature_user_id'] = null;
                $selectedRow['action_sig_x'] = null;
                $selectedRow['action_sig_y'] = null;
                $selectedRow['action_sig_scale'] = null;

                $logs[$actionRowIndex] = $selectedRow;
                $serviceRequest->update([
                    'action_logs' => $logs,
                ]);

                return response()->json([
                    'ok' => true,
                    'message' => 'Deleted successfully.',
                ]);
            }

            $existingSignature = trim((string) ($selectedRow['signature'] ?? ''));
            $existingSignatureUserId = (int) ($selectedRow['signature_user_id'] ?? 0);
            if ($existingSignature !== '' && $existingSignatureUserId !== (int) Auth::id()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'You can only update your own signature.',
                ], 403);
            }

            $selectedRow['signature'] = $this->storeAuxiliarySignature($signatureData, null, $existingSignature);
            $selectedRow['signature_user_id'] = Auth::id();
            $existingActionUserId = (int) ($selectedRow['action_user_id'] ?? 0);
            $selectedRow['action_user_id'] = $existingActionUserId > 0 ? $existingActionUserId : Auth::id();

            $selectedRow['action_sig_x'] = $xRatio;
            $selectedRow['action_sig_y'] = $yRatio;
            $selectedRow['action_sig_scale'] = $scale;

            $logs[$actionRowIndex] = $selectedRow;
            $serviceRequest->update([
                'action_logs' => $logs,
            ]);

            return response()->json([
                'ok' => true,
                'message' => 'Saved successfully.',
            ]);
        }

        if (!$this->hasNotedBySignatureColumn()) {
            return response()->json([
                'ok' => false,
                'message' => 'Supervisor signature column is not available.',
            ], 422);
        }

        $existingNotedSignature = trim((string) ($serviceRequest->noted_by_signature ?? ''));
        $firstRow = is_array($logs[0] ?? null) ? $logs[0] : $selectedRow;

        if ($clearRequested) {
            $existingNotedSignatureUserId = (int) ($firstRow['noted_sig_user_id'] ?? 0);
            if ($existingNotedSignature !== '' && $existingNotedSignatureUserId !== (int) Auth::id()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'You can only delete your own signature.',
                ], 403);
            }

            $this->deleteSignatureFile($existingNotedSignature);

            $firstRow['noted_sig_x'] = null;
            $firstRow['noted_sig_y'] = null;
            $firstRow['noted_sig_scale'] = null;
            $firstRow['noted_sig_user_id'] = null;
            $logs[0] = $firstRow;

            $serviceRequest->update([
                'noted_by_signature' => null,
                'action_logs' => $logs,
            ]);

            return response()->json([
                'ok' => true,
                'message' => 'Deleted successfully.',
            ]);
        }

        $existingNotedSignatureUserId = (int) ($firstRow['noted_sig_user_id'] ?? 0);
        if ($existingNotedSignature !== '' && $existingNotedSignatureUserId !== (int) Auth::id()) {
            return response()->json([
                'ok' => false,
                'message' => 'You can only update your own signature.',
            ], 403);
        }

        $firstRow['noted_sig_x'] = $xRatio;
        $firstRow['noted_sig_y'] = $yRatio;
        $firstRow['noted_sig_scale'] = $scale;
        $firstRow['noted_sig_user_id'] = Auth::id();
        $logs[0] = $firstRow;

        $serviceRequest->update([
            'noted_by_signature' => $this->storeAuxiliarySignature($signatureData, null, $existingNotedSignature),
            'action_logs' => $logs,
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Saved successfully.',
        ]);
    }

    public function downloadPdf(ServiceRequest $serviceRequest): Response
    {
        abort_unless($this->canAccess($serviceRequest), 403);

        $pdf = Pdf::loadView('service-requests.pdf', [
            'serviceRequest' => $serviceRequest,
        ]);

        return $pdf->download($serviceRequest->reference_code . '.pdf');
    }

    public function updateStatus(Request $request, ServiceRequest $serviceRequest): RedirectResponse
    {
        abort_unless($this->canManageStatus($serviceRequest), 403);

        $validated = $request->validate([
            'status' => ['required', 'in:pending,checking,approved,ongoing'],
        ]);

        $now = now();
        $updates = [
            'status' => $validated['status'],
        ];

        if ($validated['status'] === 'pending') {
            $updates['pending_at'] = $now;
            $updates['checking_at'] = null;
            $updates['approved_at'] = null;
            $updates['rejected_at'] = null;
            $updates['completed_at'] = null;
            $updates['received_by_user_id'] = null;
            $updates['received_at'] = null;
            $updates['assigned_to_user_id'] = null;
            $updates['assigned_by_user_id'] = null;
            $updates['contact_chat_status'] = null;
            $updates['contact_chat_requested_at'] = null;
            $updates['contact_chat_decided_at'] = null;
        }

        if ($validated['status'] === 'checking') {
            $updates['checking_at'] = $now;
            $updates['pending_at'] = $serviceRequest->pending_at ?? $serviceRequest->created_at;
            $updates['approved_at'] = null;
            $updates['completed_at'] = null;
        }

        if ($validated['status'] === 'approved') {
            $updates['approved_at'] = $now;
            $updates['completed_at'] = $now;
            $updates['pending_at'] = $serviceRequest->pending_at ?? $serviceRequest->created_at;
            $updates['checking_at'] = $serviceRequest->checking_at ?? $serviceRequest->updated_at;
            $updates['approved_by_user_id'] = Auth::id();
        }

        if ($this->isChatLockedForStatus((string) $validated['status'])) {
            $updates['contact_chat_status'] = null;
            $updates['contact_chat_requested_at'] = null;
            $updates['contact_chat_decided_at'] = null;
        }

        if ($validated['status'] === 'approved') {
            $affected = ServiceRequest::query()
                ->whereKey($serviceRequest->id)
                ->where('status', '!=', 'approved')
                ->update($updates);

            if ($affected === 0) {
                $serviceRequest->refresh();
                $approverId = (int) ($serviceRequest->approved_by_user_id ?? 0);
                $approverName = '';

                if ($approverId > 0) {
                    $approverName = trim((string) User::query()->whereKey($approverId)->value('name'));
                }

                if ($approverId === (int) Auth::id()) {
                    $message = 'You already approved this request.';
                } elseif ($approverName !== '') {
                    $message = 'This request was already approved by ' . $approverName . '.';
                } else {
                    $message = 'This request was already approved by another user.';
                }

                return redirect()
                    ->route('service-requests.index')
                    ->with('status', $message);
            }

            $serviceRequest->refresh();
        } else {
            $serviceRequest->update($updates);
        }

        if ($validated['status'] === 'pending' || $this->isChatLockedForStatus((string) $validated['status'])) {
            $this->deleteChatMessagesWithAttachments($serviceRequest);
        }

        $routeParams = ['serviceRequest' => $serviceRequest];
        if ($validated['status'] === 'pending') {
            $routeParams['skip_auto_checking'] = '1';
        } else {
            $routeParams += $this->listingContextFromRequest($request);
        }

        return redirect()
            ->route('service-requests.edit', $routeParams)
            ->with('status', 'Request status updated successfully.');
    }

    private function generateReferenceCode(string $departmentCode, string $requestDate): string
    {
        $datePart = date('dmY', strtotime($requestDate));
        $counterName = 'service_requests';

        DB::table('service_request_counters')->insertOrIgnore([
            'name' => $counterName,
            'next_sequence' => ((int) ServiceRequest::query()->max('id')) + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $counter = DB::table('service_request_counters')
            ->where('name', $counterName)
            ->lockForUpdate()
            ->first();

        $sequence = max(1, (int) ($counter?->next_sequence ?? 1));

        DB::table('service_request_counters')
            ->where('name', $counterName)
            ->update([
                'next_sequence' => $sequence + 1,
                'updated_at' => now(),
            ]);

        return sprintf('SRF-%s-%05d', $datePart, $sequence);
    }

    private function listingContextFromRequest(Request $request): array
    {
        $context = [];
        $status = trim((string) $request->query('status'));
        $received = trim((string) $request->query('received'));
        $assigned = trim((string) $request->query('assigned'));
        $search = trim((string) $request->query('q'));
        $chatRequest = trim((string) $request->query('chat_request'));

        if (in_array($status, ['pending', 'checking', 'approved', 'ongoing', 'archived'], true)) {
            $context['status'] = $status;
        }

        if ($received === 'me') {
            $context['received'] = 'me';
        }

        if ($assigned === 'me') {
            $context['assigned'] = 'me';
        }

        if ($search !== '') {
            $context['q'] = $search;
        }

        if (in_array($chatRequest, ['pending', 'accepted', 'rejected'], true)) {
            $context['chat_request'] = $chatRequest;
        }

        return $context;
    }

    private function normalizeReferenceCode(string $referenceCode): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($referenceCode)));
    }

    private function normalizeTrackEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function escapeLikeSearch(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    private function requiresTrackVerification(ServiceRequest $serviceRequest): bool
    {
        // All public tracking access must be verified by email.
        return true;
    }

    private function maskedTrackEmail(string $email): string
    {
        $normalized = $this->normalizeTrackEmail($email);
        if ($normalized === '' || !str_contains($normalized, '@')) {
            return 'your registered email';
        }

        [$localPart, $domainPart] = explode('@', $normalized, 2);
        $maskedLocal = Str::substr($localPart, 0, 1)
            . str_repeat('*', max(2, max(0, Str::length($localPart) - 1)));

        $domainSegments = explode('.', $domainPart);
        $domainName = (string) ($domainSegments[0] ?? '');
        $domainSuffix = implode('.', array_slice($domainSegments, 1));

        $maskedDomain = Str::substr($domainName, 0, 1)
            . str_repeat('*', max(2, max(0, Str::length($domainName) - 1)));

        if ($domainSuffix !== '') {
            $maskedDomain .= '.' . $domainSuffix;
        }

        return $maskedLocal . '@' . $maskedDomain;
    }

    private function trackAccessCodeCacheKey(string $normalizedReferenceCode): string
    {
        return 'track-access-code:' . $normalizedReferenceCode;
    }

    private function trackAccessLockCacheKey(string $normalizedReferenceCode): string
    {
        return 'track-access-lock:' . $normalizedReferenceCode;
    }

    private function trackAccessCooldownCacheKey(string $normalizedReferenceCode): string
    {
        return 'track-access-cooldown:' . $normalizedReferenceCode;
    }

    private function hashTrackAccessCode(string $code): string
    {
        $secret = config('app.track_access_secret');
        if (!$secret || trim((string) $secret) === '') {
            throw new \RuntimeException('Track access secret not configured. Set TRACK_ACCESS_SECRET in .env');
        }
        return hash_hmac('sha256', $code, (string) $secret);
    }


    private function hasTrackAccess(Request $request, ServiceRequest $serviceRequest): bool
    {
        return $this->trackAccessExpiresAt($request, $serviceRequest) !== null;
    }

    private function trackAccessExpiresAt(Request $request, ServiceRequest $serviceRequest): ?int
    {
        $this->pruneExpiredTrackAccess($request);

        $accessMap = (array) $request->session()->get('track_access', []);
        $sessionKey = $this->normalizeReferenceCode((string) $serviceRequest->reference_code);
        $expiresAt = (int) ($accessMap[$sessionKey] ?? 0);

        if ($expiresAt <= now()->timestamp) {
            if (isset($accessMap[$sessionKey])) {
                unset($accessMap[$sessionKey]);
                $request->session()->put('track_access', $accessMap);
            }

            return null;
        }

        return $expiresAt;
    }

    private function grantTrackAccess(Request $request, ServiceRequest $serviceRequest): void
    {
        $this->pruneExpiredTrackAccess($request);

        $accessMap = (array) $request->session()->get('track_access', []);
        $sessionKey = $this->normalizeReferenceCode((string) $serviceRequest->reference_code);
        $accessMap[$sessionKey] = now()->addDay()->timestamp;

        $request->session()->put('track_access', $accessMap);
    }

    private function pruneExpiredTrackAccess(Request $request): void
    {
        $accessMap = (array) $request->session()->get('track_access', []);
        if ($accessMap === []) {
            return;
        }

        $nowTimestamp = now()->timestamp;
        $activeAccess = array_filter(
            $accessMap,
            static fn($expiresAt): bool => (int) $expiresAt > $nowTimestamp
        );

        if ($activeAccess !== $accessMap) {
            $request->session()->put('track_access', $activeAccess);
        }
    }

    private function issueSignatureViewToken(Request $request, ServiceRequest $serviceRequest): string
    {
        $sessionKey = 'signature_view_tokens';
        $nowTimestamp = now()->timestamp;
        $tokenMap = (array) $request->session()->get($sessionKey, []);

        foreach ($tokenMap as $tokenHash => $payload) {
            $expiresAt = is_array($payload) ? (int) ($payload['expires_at'] ?? 0) : 0;
            if ($expiresAt <= $nowTimestamp) {
                unset($tokenMap[$tokenHash]);
            }
        }

        $token = Str::random(64);
        $secret = config('app.track_access_secret');
        if (!$secret || trim((string) $secret) === '') {
            throw new \RuntimeException('Track access secret not configured. Set TRACK_ACCESS_SECRET in .env');
        }
        $tokenHash = hash_hmac('sha256', $token, (string) $secret);

        $tokenMap[$tokenHash] = [
            'service_request_id' => (int) $serviceRequest->id,
            'expires_at' => now()->addMinutes(3)->timestamp,
        ];

        $request->session()->put($sessionKey, $tokenMap);

        return $token;
    }

    private function consumeSignatureViewToken(Request $request, ServiceRequest $serviceRequest): bool
    {
        $token = trim((string) $request->query('token'));
        if ($token === '') {
            return false;
        }

        $sessionKey = 'signature_view_tokens';
        $nowTimestamp = now()->timestamp;
        $tokenMap = (array) $request->session()->get($sessionKey, []);

        foreach ($tokenMap as $tokenHash => $payload) {
            $expiresAt = is_array($payload) ? (int) ($payload['expires_at'] ?? 0) : 0;
            if ($expiresAt <= $nowTimestamp) {
                unset($tokenMap[$tokenHash]);
            }
        }

        $secret = config('app.track_access_secret');
        if (!$secret || trim((string) $secret) === '') {
            throw new \RuntimeException('Track access secret not configured. Set TRACK_ACCESS_SECRET in .env');
        }
        $tokenHash = hash_hmac('sha256', $token, (string) $secret);
        $payload = $tokenMap[$tokenHash] ?? null;

        if (!is_array($payload)) {
            $request->session()->put($sessionKey, $tokenMap);

            return false;
        }

        $requestId = (int) ($payload['service_request_id'] ?? 0);
        if ($requestId !== (int) $serviceRequest->id) {
            $request->session()->put($sessionKey, $tokenMap);

            return false;
        }

        unset($tokenMap[$tokenHash]);
        $request->session()->put($sessionKey, $tokenMap);

        return true;
    }

    private function hasDescriptionPhotosColumn(): bool
    {
        return Schema::hasColumn('service_requests', 'description_photos');
    }

    private function hasDescriptionPhotoMetadataColumn(): bool
    {
        static $hasColumn = null;

        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('service_requests', 'description_photo_metadata');
        }

        return (bool) $hasColumn;
    }

    private function hasApprovedSignatureMetadataColumn(): bool
    {
        static $hasColumn = null;

        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('service_requests', 'approved_signature_metadata');
        }

        return (bool) $hasColumn;
    }

    private function hasNotedBySignatureColumn(): bool
    {
        static $hasColumn = null;

        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('service_requests', 'noted_by_signature');
        }

        return (bool) $hasColumn;
    }

    private function validatedData(Request $request, ?ServiceRequest $serviceRequest = null): array
    {
        $validated = $request->validate([
            'request_date' => ['required', 'date'],
            'department_code' => ['nullable', 'string', 'max:30'],
            'request_category' => ['nullable', 'string', 'max:100'],
            'application_system_name' => ['required', 'string', 'max:255'],
            'expected_completion_date' => ['nullable', 'date'],
            'expected_completion_time' => ['nullable', 'date_format:H:i'],
            'contact_last_name' => ['required', 'string', 'max:255'],
            'contact_first_name' => ['required', 'string', 'max:255'],
            'contact_middle_name' => ['nullable', 'string', 'max:255'],
            'contact_suffix_name' => ['nullable', 'string', 'max:100'],
            'office' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:255'],
            'landline' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+() \-]*$/'],
            'mobile_no' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+() \-]*$/'],
            'email_address' => ['required', 'string', 'email', 'max:255'],
            'description_request' => ['required', 'string', 'max:5000'],
            'description_photos' => ['nullable', 'array', 'max:3'],
            'description_photos.*' => ['nullable', 'mimes:jpg,jpeg,png,gif,bmp,svg,webp,pdf', 'max:5120'],
            'approved_by_name' => ['nullable', 'string', 'max:255'],
            'approved_by_signature' => ['nullable', 'string', 'max:255'],
            'approved_by_signature_mode' => ['nullable', 'in:draw,upload'],
            'approved_by_signature_drawn' => ['nullable', 'string', 'max:8000000'],
            'approved_by_signature_upload' => ['nullable', 'image', 'max:5120'],
            'approved_by_position' => ['nullable', 'string', 'max:255'],
            'approved_date' => ['nullable', 'date'],
            'kmits_date' => ['required', 'date'],
            'time_received' => ['nullable', 'date_format:H:i'],
            'action_log_date' => ['nullable', 'array', 'max:5'],
            'action_log_date.*' => ['nullable', 'date'],
            'action_log_time' => ['nullable', 'array', 'max:5'],
            'action_log_time.*' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'action_log_action_date' => ['nullable', 'array', 'max:5'],
            'action_log_action_date.*' => ['nullable', 'date'],
            'action_log_action_time' => ['nullable', 'array', 'max:5'],
            'action_log_action_time.*' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'action_log_action_taken' => ['nullable', 'array', 'max:5'],
            'action_log_action_taken.*' => ['nullable', 'string', 'max:10000'],
            'action_log_action_officer' => ['nullable', 'array', 'max:5'],
            'action_log_action_officer.*' => ['nullable', 'string', 'max:255'],
            'action_log_signature_drawn' => ['nullable', 'array', 'max:5'],
            'action_log_signature_drawn.*' => ['nullable', 'string', 'max:8000000'],
            'noted_by_name' => ['nullable', 'string', 'max:255'],
            'noted_by_signature_drawn' => ['nullable', 'string', 'max:8000000'],
            'noted_by_position' => ['nullable', 'string', 'max:255'],
            'noted_by_date_signed' => ['nullable', 'date'],
        ]);

        unset($validated['description_photos']);
        unset($validated['approved_by_signature_mode'], $validated['approved_by_signature_drawn'], $validated['approved_by_signature_upload']);

        // These fields are optional in the form but DB columns are non-nullable strings.
        $validated['approved_by_name'] = trim((string) ($validated['approved_by_name'] ?? ''));
        $validated['approved_by_position'] = trim((string) ($validated['approved_by_position'] ?? ''));

        $actionDateRows = $validated['action_log_action_date'] ?? [];
        $actionTimeRows = array_map(fn($value): string => $this->normalizeActionLogTime($value), $validated['action_log_action_time'] ?? []);
        $actionRows = $validated['action_log_action_taken'] ?? [];
        $officerRows = $validated['action_log_action_officer'] ?? [];
        $signatureRows = $validated['action_log_signature_drawn'] ?? [];
        $this->validateActionLogStepOrder($actionDateRows, $actionTimeRows, $actionRows, $officerRows);
        $existingLogs = $serviceRequest !== null && is_array($serviceRequest->action_logs)
            ? $serviceRequest->action_logs
            : [];

        $actionLogs = [];
        for ($i = 0; $i < 5; $i++) {
            $existingRow = is_array($existingLogs[$i] ?? null) ? $existingLogs[$i] : [];
            $submittedSignature = trim((string) ($signatureRows[$i] ?? ''));
            $databaseSignature = trim((string) ($existingRow['signature'] ?? ''));
            $signaturePath = $serviceRequest !== null
                ? $this->storeAuxiliarySignature($databaseSignature, null, $databaseSignature)
                : $this->storeAuxiliarySignature($submittedSignature, null, null);

            $row = [
                'action_date' => $actionDateRows[$i] ?? null,
                'action_time' => $actionTimeRows[$i] ?? null,
                'action_taken' => $actionRows[$i] ?? null,
                'action_officer' => $officerRows[$i] ?? null,
                'signature' => $signaturePath,
                'signature_user_id' => $existingRow['signature_user_id'] ?? null,
                'action_user_id' => $existingRow['action_user_id'] ?? null,
                'action_sig_x' => $existingRow['action_sig_x'] ?? null,
                'action_sig_y' => $existingRow['action_sig_y'] ?? null,
                'action_sig_scale' => $existingRow['action_sig_scale'] ?? null,
                'noted_sig_x' => $existingRow['noted_sig_x'] ?? null,
                'noted_sig_y' => $existingRow['noted_sig_y'] ?? null,
                'noted_sig_scale' => $existingRow['noted_sig_scale'] ?? null,
                'noted_sig_user_id' => $existingRow['noted_sig_user_id'] ?? null,
            ];

            if (
                filled($row['action_date'])
                || filled($row['action_time'])
                || filled($row['action_taken'])
                || filled($row['action_officer'])
                || filled($row['signature'])
            ) {
                $actionLogs[] = $row;
            }
        }

        $validated['action_logs'] = $actionLogs !== [] ? $actionLogs : null;

        if ($this->hasNotedBySignatureColumn()) {
            $notedBySignature = trim((string) ($validated['noted_by_signature_drawn'] ?? ''));
            $existingNotedBySignature = trim((string) ($serviceRequest?->noted_by_signature ?? ''));
            $validated['noted_by_signature'] = $serviceRequest !== null
                ? $this->storeAuxiliarySignature($existingNotedBySignature, null, $existingNotedBySignature)
                : $this->storeAuxiliarySignature($notedBySignature, null, null);
        }

        unset(
            $validated['action_log_action_date'],
            $validated['action_log_action_time'],
            $validated['action_log_action_taken'],
            $validated['action_log_action_officer'],
            $validated['action_log_signature_drawn'],
            $validated['noted_by_signature_drawn']
        );

        return $validated;
    }

    private function storeDescriptionPhotos(Request $request, ?array $existingPhotos = null): ?array
    {
        $uploadedPhotos = $request->file('description_photos');

        if ($uploadedPhotos instanceof \Illuminate\Http\UploadedFile) {
            $uploadedPhotos = [$uploadedPhotos];
        } elseif (!is_array($uploadedPhotos)) {
            $uploadedPhotos = [];
        }

        if ($uploadedPhotos === []) {
            return $existingPhotos !== [] ? $existingPhotos : null;
        }

        $stored = [];
        foreach ($uploadedPhotos as $photo) {
            if (!$this->isValidImageUpload($photo)) {
                continue;
            }

            $realPath = $photo->getRealPath();
            if ($realPath === false) {
                continue;
            }

            $rawBinary = (string) file_get_contents($realPath);
            $rawMime = (string) ($photo->getMimeType() ?: 'image/png');

            if ($rawBinary === '') {
                continue;
            }

            [$binary, $mime] = EncryptedSignature::optimizePhotoBinary($rawBinary, $rawMime);

            $dataUri = $this->buildImageDataUri($binary, $mime);
            if ($dataUri !== '') {
                $stored[] = $dataUri;
            }
        }

        return $stored !== [] ? $stored : ($existingPhotos !== [] ? $existingPhotos : null);
    }

    private function buildDescriptionPhotoMetadata(?array $photoPaths): ?array
    {
        $paths = array_values(array_filter(
            array_map(static fn($path): string => trim((string) $path), (array) $photoPaths),
            static fn(string $path): bool => $path !== ''
        ));

        if ($paths === []) {
            return null;
        }

        $disk = Storage::disk('public');
        $metadata = [];

        foreach ($paths as $path) {
            $decodedDataUri = $this->decodeImageDataUri($path);
            if (is_array($decodedDataUri)) {
                $binary = (string) ($decodedDataUri['binary'] ?? '');
                $mime = trim((string) ($decodedDataUri['mime'] ?? 'image/png'));

                $metadata[] = [
                    'source' => 'database',
                    'exists' => $binary !== '',
                    'mime_type' => $mime !== '' ? $mime : 'image/png',
                    'size_bytes' => strlen($binary),
                    'sha256' => $binary !== '' ? hash('sha256', $binary) : null,
                ];

                continue;
            }

            $normalizedPath = trim(str_replace('\\', '/', $path));
            if ($normalizedPath === '' || str_contains($normalizedPath, '..') || !str_starts_with($normalizedPath, 'service-request-')) {
                $metadata[] = [
                    'path' => $path,
                    'exists' => false,
                    'error' => 'Invalid or unsafe path',
                ];

                continue;
            }

            if (!$disk->exists($normalizedPath)) {
                $metadata[] = [
                    'path' => $path,
                    'exists' => false,
                ];

                continue;
            }

            $realPath = $disk->path($normalizedPath);
            $realPathResolved = realpath($realPath);
            if ($realPathResolved === false) {
                $metadata[] = [
                    'path' => $path,
                    'exists' => false,
                    'error' => 'Invalid path resolution',
                ];
                continue;
            }

            $storagePath = $disk->path('');
            $storagePathResolved = realpath($storagePath);
            if ($storagePathResolved === false || !str_starts_with($realPathResolved, $storagePathResolved)) {
                $metadata[] = [
                    'path' => $path,
                    'exists' => false,
                    'error' => 'Path outside allowed directory',
                ];
                continue;
            }

            $binary = (string) $disk->get($normalizedPath);

            $safeMimeType = $disk->mimeType($normalizedPath);
            if ($safeMimeType === false) {
                $safeMimeType = 'application/octet-stream';
            }

            $metadata[] = [
                'file_id' => hash('sha256', $normalizedPath),
                'exists' => true,
                'validated' => true,
                'mime_type' => (string) $safeMimeType,
                'size_bytes' => strlen($binary),
                'content_hash' => hash('sha256', $binary),
            ];
        }

        return $metadata !== [] ? $metadata : null;
    }

    private function storeApprovedSignature(Request $request, ?string $existingSignature = null): ?string
    {
        $mode = trim((string) $request->input('approved_by_signature_mode'));
        $clearRequested = (string) $request->input('approved_by_signature_clear') === '1';
        $uploaded = $request->file('approved_by_signature_upload');
        $existingSignaturePath = trim((string) $existingSignature);

        if ($clearRequested) {
            $this->deleteSignatureFile($existingSignaturePath);
            return '';
        }

        if ($mode === 'upload' && $uploaded !== null) {
            if (!$this->isValidImageUpload($uploaded)) {
                return $existingSignaturePath !== '' ? $existingSignaturePath : null;
            }

            $realPath = $uploaded->getRealPath();
            if ($realPath === false) {
                return $existingSignaturePath !== '' ? $existingSignaturePath : null;
            }

            $binary = (string) file_get_contents($realPath);
            $mime = (string) ($uploaded->getMimeType() ?: 'image/png');
            if ($binary !== '') {
                $newPath = EncryptedSignature::storeBinary($binary, $mime);

                if ($newPath !== '') {
                    $this->deleteSignatureFile($existingSignaturePath);

                    return $newPath;
                }
            }
        }

        if ($mode === 'draw') {
            $drawn = trim((string) $request->input('approved_by_signature_drawn'));

            $decoded = $this->decodeImageDataUri($drawn);
            if (is_array($decoded)) {
                $newPath = EncryptedSignature::storeBinary(
                    (string) ($decoded['binary'] ?? ''),
                    (string) ($decoded['mime'] ?? 'image/png')
                );

                if ($newPath !== '') {
                    $this->deleteSignatureFile($existingSignaturePath);

                    return $newPath;
                }
            }
        }

        return filled($existingSignaturePath) ? $existingSignaturePath : '';
    }

    private function buildApprovedSignatureMetadata(?string $signaturePath): ?array
    {
        $path = trim((string) $signaturePath);
        if ($path === '') {
            return null;
        }

        $decodedDataUri = $this->decodeImageDataUri($path);
        if (is_array($decodedDataUri)) {
            $binary = (string) ($decodedDataUri['binary'] ?? '');
            $mime = trim((string) ($decodedDataUri['mime'] ?? 'image/png'));

            return [
                'source' => 'database',
                'exists' => $binary !== '',
                'mime_type' => $mime !== '' ? $mime : 'image/png',
                'size_bytes' => strlen($binary),
                'sha256' => $binary !== '' ? hash('sha256', $binary) : null,
            ];
        }

        $decoded = EncryptedSignature::readBinaryFromPath($path);
        if (!is_array($decoded)) {
            return [
                'path' => $path,
                'exists' => false,
            ];
        }

        $binary = (string) ($decoded['binary'] ?? '');
        $mime = trim((string) ($decoded['mime'] ?? 'image/png'));

        if ($binary === '') {
            return [
                'path' => $path,
                'exists' => false,
            ];
        }

        return [
            'path' => $path,
            'exists' => true,
            'mime_type' => $mime !== '' ? $mime : 'image/png',
            'size_bytes' => strlen($binary),
            'sha256' => hash('sha256', $binary),
        ];
    }

    private function deleteSignatureFile(?string $signaturePath): void
    {
        EncryptedSignature::deletePath($signaturePath);
    }

    private function deleteChatAttachmentFile(?string $attachmentPath): void
    {
        $path = trim((string) $attachmentPath);

        $path = trim(str_replace('\\', '/', $path));

        if (
            $path === ''
            || !str_starts_with($path, 'service-request-chat-attachments/')
            || str_contains($path, '..')
        ) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    private function deleteChatMessagesWithAttachments(ServiceRequest $serviceRequest): void
    {
        $attachmentPaths = $serviceRequest->chatMessages()
            ->whereNotNull('attachment_path')
            ->pluck('attachment_path')
            ->all();

        foreach ($attachmentPaths as $attachmentPath) {
            $this->deleteChatAttachmentFile(is_string($attachmentPath) ? $attachmentPath : null);
        }

        $serviceRequest->chatMessages()->delete();
    }

    private function validatedKmitsData(Request $request, ServiceRequest $serviceRequest): array
    {
        $validated = $request->validate([
            'received_date' => ['nullable', 'date'],
            'received_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'description_photos' => ['nullable', 'array', 'max:3'],
            'description_photos.*' => ['nullable', 'mimes:jpg,jpeg,png,gif,bmp,svg,webp,pdf', 'max:5120'],
            'action_log_action_date' => ['nullable', 'array', 'max:5'],
            'action_log_action_date.*' => ['nullable', 'date'],
            'action_log_action_time' => ['nullable', 'array', 'max:5'],
            'action_log_action_time.*' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'action_log_action_taken' => ['nullable', 'array', 'max:5'],
            'action_log_action_taken.*' => ['nullable', 'string', 'max:10000'],
            'action_log_action_officer' => ['nullable', 'array', 'max:5'],
            'action_log_action_officer.*' => ['nullable', 'string', 'max:255'],
            'action_log_signature_drawn' => ['nullable', 'array', 'max:5'],
            'action_log_signature_drawn.*' => ['nullable', 'string', 'max:8000000'],
            'action_log_signature_upload' => ['nullable', 'array', 'max:5'],
            'action_log_signature_upload.*' => ['nullable', 'image', 'max:5120'],
            'action_log_signature_x' => ['nullable', 'array', 'max:5'],
            'action_log_signature_x.*' => ['nullable', 'numeric'],
            'action_log_signature_y' => ['nullable', 'array', 'max:5'],
            'action_log_signature_y.*' => ['nullable', 'numeric'],
            'action_log_signature_scale' => ['nullable', 'array', 'max:5'],
            'action_log_signature_scale.*' => ['nullable', 'numeric'],
            'action_log_clear' => ['nullable', 'array', 'max:5'],
            'action_log_clear.*' => ['nullable', 'boolean'],
            'noted_by_name' => ['nullable', 'string', 'max:255'],
            'noted_by_signature_drawn' => ['nullable', 'string', 'max:8000000'],
            'noted_by_signature_upload' => ['nullable', 'image', 'max:5120'],
            'noted_by_position' => ['nullable', 'string', 'max:255'],
            'noted_by_date_signed' => ['nullable', 'date'],
        ]);

        unset($validated['description_photos']);

        // Handle received_date and received_time update
        if (array_key_exists('received_date', $validated) && array_key_exists('received_time', $validated)) {
            $receivedDate = trim((string) ($validated['received_date'] ?? ''));
            $receivedTime = trim((string) ($validated['received_time'] ?? ''));
            
            if ($receivedDate !== '' && $receivedTime !== '') {
                try {
                    $validated['received_at'] = \Carbon\Carbon::createFromFormat('Y-m-d H:i', "$receivedDate $receivedTime");
                } catch (\Throwable $e) {
                    $validated['received_at'] = $serviceRequest->received_at;
                }
            } elseif ($receivedDate !== '') {
                try {
                    $validated['received_at'] = \Carbon\Carbon::createFromFormat('Y-m-d', $receivedDate)->startOfDay();
                } catch (\Throwable $e) {
                    $validated['received_at'] = $serviceRequest->received_at;
                }
            }
        }
        
        unset($validated['received_date'], $validated['received_time']);

        if (array_key_exists('time_received', $validated) && trim((string) $validated['time_received']) === '') {
            $validated['time_received'] = null;
        }

        $hasActionLogSubmission = $request->hasAny([
            'action_log_action_date',
            'action_log_action_time',
            'action_log_action_taken',
            'action_log_action_officer',
            'action_log_signature_drawn',
            'action_log_signature_x',
            'action_log_signature_y',
            'action_log_signature_scale',
        ]);

        $actionDateRows = $validated['action_log_action_date'] ?? [];
        $actionTimeRows = array_map(fn($value): string => $this->normalizeActionLogTime($value), $validated['action_log_action_time'] ?? []);
        $actionRows = $validated['action_log_action_taken'] ?? [];
        $officerRows = $validated['action_log_action_officer'] ?? [];
        $signatureXRows = $validated['action_log_signature_x'] ?? [];
        $signatureYRows = $validated['action_log_signature_y'] ?? [];
        $signatureScaleRows = $validated['action_log_signature_scale'] ?? [];
        $clearRows = $validated['action_log_clear'] ?? [];
        $signatureUploads = $request->file('action_log_signature_upload', []);
        $this->validateActionLogStepOrder($actionDateRows, $actionTimeRows, $actionRows, $officerRows);

        // Get existing action logs from database to preserve signatures correctly
        $existingLogs = is_array($serviceRequest->action_logs) ? $serviceRequest->action_logs : [];

        $actionLogs = [];
        $currentUserId = (int) (Auth::id() ?? 0);
        
        // Check if received date/time fields are locked (only editable by receiver)
        $receivedByUserId = (int) ($serviceRequest->received_by_user_id ?? 0);
        $receivedLockedByOther = $receivedByUserId > 0 && $receivedByUserId !== $currentUserId;

        if (!$hasActionLogSubmission) {
            $actionLogs = $existingLogs;
        } else {
            for ($i = 0; $i < 5; $i++) {
                $actionSignatureUpload = is_array($signatureUploads) ? ($signatureUploads[$i] ?? null) : null;
                $existingRow = is_array($existingLogs[$i] ?? null) ? $existingLogs[$i] : [];
                $existingRowHasValues = $this->actionLogRowHasValues($existingRow);
                $rowOwnerId = (int) ($existingRow['action_user_id'] ?? 0);
                $existingRowHasWorkValues = $this->actionLogRowHasActionWorkValues($existingRow);
                $workOwnerId = (int) ($existingRow['action_work_user_id'] ?? 0);
                if ($workOwnerId === 0 && $existingRowHasWorkValues) {
                    $workOwnerId = $rowOwnerId;
                }
                $workLockedByOther = $workOwnerId > 0
                    && $workOwnerId !== $currentUserId
                    && $existingRowHasWorkValues;

                $clearRowRequested = filter_var($clearRows[$i] ?? false, FILTER_VALIDATE_BOOLEAN);

                // Get the actual existing signature and metadata from the database
                $databaseSignature = trim((string) (is_array($existingLogs[$i] ?? null) ? ($existingLogs[$i]['signature'] ?? '') : ''));
                $storedSignature = $this->storeAuxiliarySignature(
                    $databaseSignature,
                    $actionSignatureUpload,
                    $databaseSignature
                );

                if ($clearRowRequested && !$receivedLockedByOther && !$workLockedByOther) {
                    $this->deleteSignatureFile($databaseSignature);
                    continue;
                }

                $preserveSignedRow = filled($storedSignature);
                $actionDateValue = $workLockedByOther ? ($existingRow['action_date'] ?? null) : ($actionDateRows[$i] ?? null);
                $actionTimeValue = $workLockedByOther ? ($existingRow['action_time'] ?? null) : ($actionTimeRows[$i] ?? null);
                $actionTakenValue = $workLockedByOther ? ($existingRow['action_taken'] ?? null) : ($actionRows[$i] ?? null);
                $actionOfficerValue = $workLockedByOther ? ($existingRow['action_officer'] ?? null) : ($officerRows[$i] ?? null);

                // Always prefer the DB-stored position over the stale form hidden-input value.
                // The hidden inputs are rendered at page-load time, so if the admin adds or moves
                // a signature via print-preview auto-save AFTER the page loaded, those positions
                // are only in the DB, not in the submitted form fields.
                $posX = array_key_exists('action_sig_x', $existingRow) ? $existingRow['action_sig_x'] : ($signatureXRows[$i] ?? null);
                $posY = array_key_exists('action_sig_y', $existingRow) ? $existingRow['action_sig_y'] : ($signatureYRows[$i] ?? null);
                $posScale = array_key_exists('action_sig_scale', $existingRow) ? $existingRow['action_sig_scale'] : ($signatureScaleRows[$i] ?? null);

                $row = [
                    // Use submitted values directly (including empty strings from Clear button).
                    // Empty values will be filtered out by actionLogRowHasValues() below.
                    'action_date' => $actionDateValue,
                    'action_time' => $actionTimeValue,
                    'action_taken' => $actionTakenValue,
                    'action_officer' => $actionOfficerValue,
                    'signature' => $storedSignature,
                    'signature_user_id' => $existingRow['signature_user_id'] ?? null,
                    'action_user_id' => $rowOwnerId > 0 ? $rowOwnerId : null,
                    'action_work_user_id' => $workOwnerId > 0 ? $workOwnerId : null,
                    // Preserve action signature position from DB (never overwrite with stale form values)
                    'action_sig_x' => $posX,
                    'action_sig_y' => $posY,
                    'action_sig_scale' => $posScale,
                    // Preserve noted-by signature coords stored in action_logs[0]; these are only
                    // written by savePrintSignature() and must survive a Save/Update cycle.
                    'noted_sig_x' => $existingRow['noted_sig_x'] ?? null,
                    'noted_sig_y' => $existingRow['noted_sig_y'] ?? null,
                    'noted_sig_scale' => $existingRow['noted_sig_scale'] ?? null,
                    'noted_sig_user_id' => $existingRow['noted_sig_user_id'] ?? null,
                ];

                if (blank($row['action_officer'] ?? null) && $this->actionLogRowIsReadyForOfficer($row)) {
                    $row['action_officer'] = (string) (Auth::user()?->name ?? '');
                }

                // A row is considered intentionally cleared when its Date field is empty.
                $rowIsCleared = !filled($row['action_date'] ?? null) && !$preserveSignedRow;

                // Only include rows that have actual values (filters out cleared rows)
                if (!$rowIsCleared && $this->actionLogRowHasValues($row)) {
                    if ((int) ($row['action_user_id'] ?? 0) === 0) {
                        $row['action_user_id'] = $currentUserId;
                    }
                    if (!$workLockedByOther && $this->actionLogRowHasActionWorkValues($row)) {
                        $row['action_work_user_id'] = (int) ($row['action_work_user_id'] ?? 0) > 0
                            ? $row['action_work_user_id']
                            : $currentUserId;
                    }
                    if (!$this->actionLogRowHasActionWorkValues($row)) {
                        $row['action_work_user_id'] = null;
                    }
                    $actionLogs[] = $row;
                }
            }
        }

        $validated['action_logs'] = $actionLogs !== [] ? $actionLogs : null;

        if ($this->hasNotedBySignatureColumn()) {
            $databaseNotedBySignature = trim((string) ($serviceRequest->noted_by_signature ?? ''));
            $validated['noted_by_signature'] = $this->storeAuxiliarySignature(
                $databaseNotedBySignature,
                $request->file('noted_by_signature_upload'),
                $databaseNotedBySignature
            );
        }

        unset(
            $validated['action_log_date'],
            $validated['action_log_time'],
            $validated['action_log_action_date'],
            $validated['action_log_action_time'],
            $validated['action_log_action_taken'],
            $validated['action_log_action_officer'],
            $validated['action_log_signature_drawn'],
            $validated['action_log_signature_upload'],
            $validated['action_log_signature_x'],
            $validated['action_log_signature_y'],
            $validated['action_log_signature_scale'],
            $validated['action_log_clear'],
            $validated['noted_by_signature_drawn']
        );

        unset($validated['noted_by_signature_upload']);

        return $validated;
    }

    private function actionLogRowHasValues(array $row): bool
    {
        return filled($row['date'] ?? null)
            || filled($row['time'] ?? null)
            || filled($row['action_date'] ?? null)
            || filled($row['action_time'] ?? null)
            || filled($row['action_taken'] ?? null)
            || filled($row['action_officer'] ?? null)
            || filled($row['signature'] ?? null);
    }

    private function actionLogRowHasWorkValues(array $row): bool
    {
        return filled($row['date'] ?? null)
            || filled($row['time'] ?? null)
            || filled($row['action_date'] ?? null)
            || filled($row['action_time'] ?? null)
            || filled($row['action_taken'] ?? null)
            || filled($row['signature'] ?? null);
    }

    private function actionLogRowHasActionWorkValues(array $row): bool
    {
        return filled($row['action_date'] ?? null)
            || filled($row['action_time'] ?? null)
            || filled($row['action_taken'] ?? null)
            || filled($row['action_officer'] ?? null);
    }

    private function actionLogRowIsReadyForOfficer(array $row): bool
    {
        return filled($row['date'] ?? null)
            && filled($row['time'] ?? null)
            && filled($row['action_date'] ?? null)
            && filled($row['action_time'] ?? null)
            && filled($row['action_taken'] ?? null);
    }

    private function actionLogRowIsCompleteForLock(array $row): bool
    {
        return $this->actionLogRowIsReadyForOfficer($row)
            && filled($row['action_officer'] ?? null);
    }

    private function normalizeActionLogTime(mixed $value): string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return '';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $value) === 1) {
            return substr($value, 0, 5);
        }

        return $value;
    }

    private function validateActionLogStepOrder(
        array $actionDateRows,
        array $actionTimeRows,
        array $actionRows,
        array $officerRows
    ): void {
        $columns = [
            ['field' => 'action_log_action_date', 'label' => 'Date', 'values' => $actionDateRows],
            ['field' => 'action_log_action_time', 'label' => 'Time', 'values' => $actionTimeRows],
            ['field' => 'action_log_action_taken', 'label' => 'Action Taken', 'values' => $actionRows],
            ['field' => 'action_log_action_officer', 'label' => 'Action Officer', 'values' => $officerRows],
        ];

        $errors = [];

        for ($rowIndex = 0; $rowIndex < 5; $rowIndex++) {
            $previousIsFilled = true;
            $rowValues = array_map(
                fn(array $column): string => trim((string) ($column['values'][$rowIndex] ?? '')),
                $columns
            );
            $rowHasAnyValue = collect($rowValues)->contains(fn(string $value): bool => $value !== '');

            // If no field in this row has a value the user is clearing/leaving it empty —
            // skip all sequential-order checks so clearing a row is always allowed.
            if (!$rowHasAnyValue) {
                continue;
            }

            $dateValue = trim((string) ($columns[0]['values'][$rowIndex] ?? ''));
            if ($dateValue === '') {
                continue; // Date cleared — treat whole row as cleared, skip validation
            }

            if ($rowIndex > 0) {
                $previousRowIsComplete = collect($columns)->every(function (array $column) use ($rowIndex): bool {
                    return trim((string) ($column['values'][$rowIndex - 1] ?? '')) !== '';
                });

                if (!$previousRowIsComplete) {
                    $errors['action_log_date.' . $rowIndex] = sprintf(
                        'Complete action log row %d before starting row %d.',
                        $rowIndex,
                        $rowIndex + 1
                    );
                }
            }

            foreach ($columns as $columnIndex => $column) {
                $value = trim((string) ($column['values'][$rowIndex] ?? ''));
                $isFilled = $value !== '';

                if ($isFilled && !$previousIsFilled) {
                    $previousColumn = $columns[$columnIndex - 1];
                    $errors[$column['field'] . '.' . $rowIndex] = sprintf(
                        'Fill %s before %s on action log row %d.',
                        $previousColumn['label'],
                        $column['label'],
                        $rowIndex + 1
                    );
                }

                $previousIsFilled = $isFilled;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function storeAuxiliarySignature(
        ?string $providedSignature,
        mixed $uploadedSignature,
        ?string $existingSignature = null
    ): ?string {
        $existingSignaturePath = trim((string) $existingSignature);
        if ($existingSignaturePath !== '' && !EncryptedSignature::isSignaturePath($existingSignaturePath)) {
            $existingSignaturePath = '';
        }

        if ($uploadedSignature !== null) {
            if (!$this->isValidImageUpload($uploadedSignature)) {
                return $existingSignaturePath !== '' ? $existingSignaturePath : null;
            }

            $realPath = $uploadedSignature->getRealPath();
            if ($realPath === false || !is_file($realPath)) {
                return $existingSignaturePath !== '' ? $existingSignaturePath : null;
            }

            $binary = (string) file_get_contents($realPath);
            $mime = (string) ($uploadedSignature->getMimeType() ?: 'image/png');

            if ($binary !== '') {
                $newPath = EncryptedSignature::storeBinary($binary, $mime);

                if ($newPath === '') {
                    return $existingSignaturePath !== '' ? $existingSignaturePath : null;
                }

                if ($existingSignaturePath !== '' && $existingSignaturePath !== $newPath) {
                    $this->deleteSignatureFile($existingSignaturePath);
                }

                return $newPath;
            }
        }

        $signatureValue = trim((string) $providedSignature);
        if ($signatureValue === '') {
            // An empty submitted signature means it was deleted. We MUST return null 
            // so the database value is cleared, instead of falling back to the existing signature.
            if ($existingSignaturePath !== '') {
                $this->deleteSignatureFile($existingSignaturePath);
            }
            return null;
        }

        $decodedDataUri = $this->decodeImageDataUri($signatureValue);
        if (is_array($decodedDataUri)) {
            $newPath = EncryptedSignature::storeBinary(
                (string) ($decodedDataUri['binary'] ?? ''),
                (string) ($decodedDataUri['mime'] ?? 'image/png')
            );

            if ($newPath === '') {
                return $existingSignaturePath !== '' ? $existingSignaturePath : null;
            }

            if ($existingSignaturePath !== '' && $existingSignaturePath !== $newPath) {
                $this->deleteSignatureFile($existingSignaturePath);
            }

            return $newPath;
        }

        if (EncryptedSignature::isSignaturePath($signatureValue)) {
            return $signatureValue;
        }

        return $existingSignaturePath !== '' ? $existingSignaturePath : null;
    }

    private function buildImageDataUri(string $binary, string $mimeType): string
    {
        $imageBinary = (string) $binary;
        if ($imageBinary === '') {
            return '';
        }

        $mime = strtolower(trim($mimeType));
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp'];

        if ($mime === '' || !in_array($mime, $allowedMimes, true)) {
            $mime = 'image/png';
        }

        // Validate magic bytes match the MIME type
        if (!$this->validateImageMagicBytes($imageBinary, $mime)) {
            return '';
        }

        // Validate size
        if (strlen($imageBinary) > self::MAX_DECODED_IMAGE_SIZE) {
            return '';
        }

        return 'data:' . $mime . ';base64,' . base64_encode($imageBinary);
    }

    private function decodeImageDataUri(?string $value): ?array
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $raw, $matches) !== 1) {
            return null;
        }

        $mimeType = strtolower(trim((string) $matches[1]));
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp'];
        if (!in_array($mimeType, $allowedMimes, true)) {
            return null;
        }

        $binary = base64_decode((string) $matches[2], true);
        if ($binary === false || $binary === '') {
            return null;
        }

        // Validate decoded size does not exceed maximum
        if (strlen($binary) > self::MAX_DECODED_IMAGE_SIZE) {
            return null;
        }

        // Validate image magic bytes match declared MIME type
        if (!$this->validateImageMagicBytes($binary, $mimeType)) {
            return null;
        }

        return [
            'mime' => $mimeType ?: 'image/png',
            'binary' => $binary,
        ];
    }

    private function scopeForUser(Builder $query): Builder
    {
        $user = Auth::user();

        if ($user?->department_status !== 'approved') {
            return $query->whereRaw('1 = 0');
        }

        $isSuperAdmin = strtolower(trim((string) $user?->role)) === 'super admin';
        if ($isSuperAdmin) {
            return $query;
        }

        $userId = (int) ($user?->id ?? 0);
        $department = trim((string) ($user?->department ?? ''));
        $isAdmin = $this->isAdmin();

        return $query->where(function (Builder $builder) use ($userId, $department, $isAdmin): void {
            $builder->where(function (Builder $approvedBuilder) use ($userId): void {
                $approvedBuilder
                    ->where('status', 'approved')
                    ->where(function (Builder $involvedBuilder) use ($userId): void {
                        $involvedBuilder
                            ->where('user_id', $userId)
                            ->orWhere('assigned_to_user_id', $userId)
                            ->orWhere('assigned_by_user_id', $userId)
                            ->orWhere('received_by_user_id', $userId)
                            ->orWhere('approved_by_user_id', $userId);
                    });
            })
                ->orWhere(function (Builder $activeBuilder) use ($userId, $department, $isAdmin): void {
                    $activeBuilder
                        ->where('status', '!=', 'approved')
                        ->where(function (Builder $accessBuilder) use ($userId, $department, $isAdmin): void {
                            $accessBuilder
                                ->where('user_id', $userId)
                                ->orWhere('assigned_to_user_id', $userId)
                                ->orWhere('assigned_by_user_id', $userId)
                                ->orWhere('received_by_user_id', $userId);

                            if ($department !== '') {
                                $accessBuilder->orWhere('department_code', $department);
                            }

                            if ($isAdmin) {
                                $accessBuilder->orWhereRaw('1 = 1');
                            }
                        });
                });
        });
    }

    private function canAccess(ServiceRequest $serviceRequest): bool
    {
        $user = Auth::user();
        if ($user?->department_status !== 'approved') {
            return false;
        }

        $isSuperAdmin = strtolower(trim((string) $user?->role)) === 'super admin';
        if ($isSuperAdmin) {
            return true;
        }

        $userId = (int) ($user?->id ?? 0);
        $receivedBy = (int) ($serviceRequest->received_by_user_id ?? 0);
        $assignedTo = (int) ($serviceRequest->assigned_to_user_id ?? 0);
        $assignedBy = (int) ($serviceRequest->assigned_by_user_id ?? 0);
        $requestorId = (int) ($serviceRequest->user_id ?? 0);
        $approvedBy = (int) ($serviceRequest->approved_by_user_id ?? 0);

        // If the ticket has been received/claimed, restrict access to the active handlers.
        // This ensures uninvolved people (or requestors) don't view the internal edit page.
        if ($receivedBy > 0) {
            return $receivedBy === $userId
                || ($assignedTo > 0 && $assignedTo === $userId)
                || ($assignedBy > 0 && $assignedBy === $userId);
        }

        $isInvolved = ($requestorId > 0 && $requestorId === $userId)
            || ($assignedTo > 0 && $assignedTo === $userId)
            || ($assignedBy > 0 && $assignedBy === $userId)
            || ($approvedBy > 0 && $approvedBy === $userId);

        if ($isInvolved) {
            return true;
        }

        if ((string) $serviceRequest->status === 'approved') {
            return false;
        }

        // Allow all admin users to access all requests regardless of department
        if ($this->isAdmin()) {
            return true;
        }

        // Allow all approved users to access all pending/checking requests
        return true;
    }

    private function isAdmin(): bool
    {
        return strtoupper((string) Auth::user()?->department) === 'ADMIN';
    }

    private function isKmits(): bool
    {
        return strtoupper((string) Auth::user()?->department) === 'KMITS';
    }

    private function isSupervisorRole(): bool
    {
        return strtolower(trim((string) Auth::user()?->role)) === 'supervisor';
    }

    private function isSupervisorUser(?User $user): bool
    {
        return strtolower(trim((string) $user?->role)) === 'supervisor';
    }

    private function isAssignedToOtherUser(ServiceRequest $serviceRequest): bool
    {
        $assignedUserId = (int) ($serviceRequest->assigned_to_user_id ?? 0);
        $currentUserId = (int) (Auth::id() ?? 0);

        return $assignedUserId > 0 && $assignedUserId !== $currentUserId;
    }

    private function canManageStatus(ServiceRequest $serviceRequest): bool
    {
        return $this->canAccess($serviceRequest);
    }

    private function isChatLockedForStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), ['approved', 'completed', 'closed'], true);
    }

    private function isChatAccepted(ServiceRequest $serviceRequest): bool
    {
        return strtolower((string) ($serviceRequest->contact_chat_status ?? '')) === 'accepted';
    }

    private function chatMessagesFor(ServiceRequest $serviceRequest, int $limit = 100): \Illuminate\Support\Collection
    {
        return $serviceRequest->chatMessages()
            ->with(['senderUser:id,name'])
            ->orderByDesc('created_at')
            ->take($limit)
            ->get()
            ->reverse()
            ->values();
    }

    private function serializedChatMessages(\Illuminate\Support\Collection $messages): array
    {
        return $messages
            ->map(function (ServiceRequestMessage $chatMessage): array {
                $isAdminMessage = strtolower((string) $chatMessage->sender_type) === 'admin';
                $senderLabel = $isAdminMessage
                    ? ('Admin' . (filled($chatMessage->senderUser?->name) ? ' - ' . $chatMessage->senderUser->name : ''))
                    : 'Requestor';
                $attachmentPath = trim((string) ($chatMessage->attachment_path ?? ''));
                $attachmentUrl = $attachmentPath !== ''
                    ? ('/storage/' . ltrim($attachmentPath, '/'))
                    : '';

                return [
                    'id' => (int) $chatMessage->id,
                    'sender_type' => $isAdminMessage ? 'admin' : 'requestor',
                    'sender_label' => $senderLabel,
                    'message' => (string) $chatMessage->message,
                    'attachment_url' => $attachmentUrl,
                    'created_at_label' => $chatMessage->created_at?->format('M j, Y g:i A') ?? '',
                ];
            })
            ->values()
            ->all();
    }

    private function trackActionUpdatesData(ServiceRequest $serviceRequest): array
    {
        $logs = is_array($serviceRequest->action_logs) ? $serviceRequest->action_logs : [];

        for ($index = count($logs) - 1; $index >= 0; $index--) {
            $row = is_array($logs[$index] ?? null) ? $logs[$index] : [];
            $actionTaken = trim((string) ($row['action_taken'] ?? ''));

            if ($actionTaken === '') {
                continue;
            }

            $date = trim((string) ($row['action_date'] ?? ''));
            $time = trim((string) ($row['action_time'] ?? ''));

            return [
                [
                    'type' => 'action',
                    'title' => 'Latest Action',
                    'row' => $index + 1,
                    'action_taken' => $actionTaken,
                    'action_officer' => trim((string) ($row['action_officer'] ?? '')),
                    'action_date_label' => $this->formatTrackActionDate($date),
                    'action_time_label' => $this->formatTrackActionTime($time),
                ]
            ];
        }

        if (filled($serviceRequest->received_by_user_id)) {
            $receivedAt = $serviceRequest->received_at
                ?? $serviceRequest->checking_at
                ?? $serviceRequest->pending_at
                ?? $serviceRequest->updated_at;
            $receiverName = (string) ($serviceRequest->receivedByUser?->name ?? 'Our support team');

            return [
                [
                    'type' => 'received',
                    'title' => 'Request Received',
                    'action_taken' => $receiverName . ' received your request and is now checking it.',
                    'action_officer' => $receiverName,
                    'action_date_label' => $receivedAt ? $receivedAt->format('M j, Y') : '',
                    'action_time_label' => $receivedAt ? $receivedAt->format('g:i A') : '',
                ]
            ];
        }

        return [];
    }

    private function formatTrackActionDate(string $date): string
    {
        if ($date === '') {
            return '';
        }

        try {
            return \Carbon\Carbon::parse($date)->format('M j, Y');
        } catch (\Throwable $exception) {
            return $date;
        }
    }

    private function formatTrackActionTime(string $time): string
    {
        if ($time === '') {
            return '';
        }

        try {
            return \Carbon\Carbon::createFromFormat('H:i', $time)->format('g:i A');
        } catch (\Throwable $exception) {
            try {
                return \Carbon\Carbon::createFromFormat('H:i:s', $time)->format('g:i:s A');
            } catch (\Throwable $innerException) {
                return $time;
            }
        }
    }

    private function approvedDepartmentOptions(bool $excludeAdmin = false, ?string $excludeDepartment = null): array
    {
        $managedDepartmentCodes = DepartmentCode::query()
            ->get(['office_name', 'code'])
            ->map(function ($item) {
                $code = trim((string) ($item->code ?? ''));
                $name = trim((string) ($item->office_name ?? ''));
                return $code !== '' ? $code : $name;
            })
            ->filter(fn(string $val): bool => $val !== '')
            ->unique()
            ->values()
            ->all();

        $approvedUserDepartments = User::query()
            ->where('department_status', 'approved')
            ->whereNotNull('department')
            ->pluck('department')
            ->map(fn($department): string => trim((string) $department))
            ->filter(fn(string $department): bool => $department !== '')
            ->unique()
            ->values()
            ->all();

        $options = array_values(array_unique(array_merge($managedDepartmentCodes, $approvedUserDepartments)));
        sort($options);

        if ($excludeAdmin) {
            $options = array_values(array_filter(
                $options,
                fn(string $department): bool => strtoupper($department) !== 'ADMIN'
            ));
        }

        if ($excludeDepartment !== null && $excludeDepartment !== '') {
            $options = array_values(array_filter(
                $options,
                fn(string $department): bool => $department !== $excludeDepartment
            ));
        }

        if ($options === []) {
            return $excludeAdmin ? [] : ['ADMIN'];
        }

        return $options;
    }

    private function approvedDepartmentPersonnelOptions(): array
    {
        $authUser = Auth::user();

        $query = User::query()
            ->where('department_status', 'approved')
            ->whereNotNull('department')
            ->whereRaw('TRIM(department) <> ?', ['']);

        if (!$this->isAdmin() && $authUser) {
            $authDepartment = trim((string) ($authUser?->department ?? ''));

            if ($authDepartment !== '') {
                $query->where('department', $authDepartment);
            } elseif ($authUser) {
                $query->whereKey((int) $authUser->id);
            }
        }

        return $query
            ->orderBy('name')
            ->get(['id', 'name', 'department'])
            ->map(function (User $user): array {
                return [
                    'id' => (int) $user->id,
                    'name' => trim((string) $user->name),
                    'department' => trim((string) $user->department),
                ];
            })
            ->filter(fn(array $entry): bool => $entry['name'] !== '')
            ->values()
            ->all();
    }

    private function isValidImageUpload($uploadedFile): bool
    {
        if (!$uploadedFile instanceof \Illuminate\Http\UploadedFile) {
            return false;
        }

        if (!$uploadedFile->isValid()) {
            return false;
        }

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/bmp',
            'application/pdf',  // Allow PDF files
        ];

        $mimeType = strtolower((string) $uploadedFile->getMimeType());
        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            return false;
        }

        $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'bmp', 'pdf'];  // Allow .pdf extension
        $extension = strtolower((string) $uploadedFile->getClientOriginalExtension());
        if (!in_array($extension, $allowedExtensions, true)) {
            return false;
        }

        $realPath = $uploadedFile->getRealPath();
        if ($realPath === false || !is_file($realPath)) {
            return false;
        }

        $normalizedPath = realpath($realPath);
        if ($normalizedPath === false || !is_file($normalizedPath)) {
            return false;
        }

        $systemTempDir = sys_get_temp_dir();
        $normalizedTempDir = realpath($systemTempDir);
        if ($normalizedTempDir !== false && !str_starts_with($normalizedPath, $normalizedTempDir)) {
            return false;
        }

        $fileSize = $uploadedFile->getSize();
        if ($fileSize === false || $fileSize > 5242880) {
            return false;
        }

        $imageInfo = @getimagesize($normalizedPath);
        if ($imageInfo === false) {
            return false;
        }

        $detectedMimeType = strtolower((string) ($imageInfo['mime'] ?? ''));
        if ($detectedMimeType !== '' && !in_array($detectedMimeType, $allowedMimeTypes, true)) {
            return false;
        }

        return true;
    }

    /**
     * Validate image magic bytes (file signatures) to ensure the binary
     * actually contains valid image data and matches the declared MIME type.
     *
     * @param string $binary Raw binary data
     * @param string $mimeType MIME type to validate against
     * @return bool True if magic bytes match the declared MIME type
     */
    private function validateImageMagicBytes(string $binary, string $mimeType): bool
    {
        if ($binary === '') {
            return false;
        }

        $mimeLower = strtolower(trim($mimeType));

        // Magic bytes for supported formats
        $magicPatterns = [
            'image/jpeg' => [0xFF, 0xD8, 0xFF], // JPEG: FF D8 FF
            'image/png' => [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A], // Full PNG signature
            'image/webp' => [0x52, 0x49, 0x46, 0x46], // WebP: 52 49 46 46 ("RIFF") + extra checks
            'image/bmp' => [0x42, 0x4D], // BMP: 42 4D ("BM")
        ];

        if (!isset($magicPatterns[$mimeLower])) {
            return false;
        }

        $pattern = $magicPatterns[$mimeLower];
        $binaryLength = strlen($binary);

        if ($binaryLength < count($pattern)) {
            return false;
        }

        // Check magic bytes match
        foreach ($pattern as $index => $byte) {
            if (ord($binary[$index]) !== $byte) {
                return false;
            }
        }

        // Extra validation for WebP: check for "WEBP" at bytes 8-11
        if ($mimeLower === 'image/webp') {
            if ($binaryLength < 12) {
                return false;
            }
            $webpSignature = substr($binary, 8, 4);
            if ($webpSignature !== 'WEBP') {
                return false;
            }
        }

        return true;
    }

    /**
     * Maximum decoded binary size for image data URIs (5MB)
     */
    private const MAX_DECODED_IMAGE_SIZE = 5242880; // 5MB in bytes
}

