@php View::share('pageTitle', 'Service Requests'); @endphp
<x-app-layout>
    <x-slot name="header" style="display:none;"></x-slot>

    @php
        $statusFilterValue = trim((string) ($statusFilter ?? ''));
        $assignedFilterValue = trim((string) ($assignedFilter ?? ''));
        $receivedFilterValue = trim((string) ($receivedFilter ?? ''));
        $receiversFilterValue = trim((string) ($receiversFilter ?? ''));
        $isExplicitStatusFilter = in_array($statusFilterValue, ['pending', 'checking', 'approved', 'ongoing', 'archived'], true);
        $isArchiveView = in_array($statusFilterValue, ['archived', 'approved', 'ongoing'], true);
        $isAssignedView = $assignedFilterValue === 'me';
        $isReceivedView = $receivedFilterValue === 'me';
        $isReceiversView = $receiversFilterValue === 'all';
        $searchQuery = trim((string) ($search ?? ''));
        $chatFilter = trim((string) ($chatRequestFilter ?? ''));
        $isSuperAdmin = (bool) ($isSuperAdmin ?? false);
        $receiverStats = $receiverStats ?? collect();
        $authUser = auth()->user();
        $roleValue = $authUser ? strtolower(trim((string) $authUser->role)) : '';
        $enableAutoRefresh = $authUser && in_array($roleValue, ['admin', 'supervisor', 'technical support'], true);
        $showAssignSummary = $enableAutoRefresh
            && ! $isArchiveView
            && ! $isAssignedView
            && ! $isReceivedView
            && ! $isReceiversView;
        $emptyColspan = 6
        + ($isSuperAdmin && !$isAssignedView ? 1 : 0)
        + ($isAssignedView ? 1 : 0)
        + ($isAssignedView && $isSuperAdmin ? 1 : 0)
        + ($isReceivedView ? 1 : 0)
        + ($isArchiveView ? 1 : 0)
        + ($showAssignSummary ? 2 : 0);

        $activeParams = [];
        if ($searchQuery !== '') {
            $activeParams['q'] = $searchQuery;
        }
        if ($chatFilter !== '') {
            $activeParams['chat_request'] = $chatFilter;
        }

        $archiveParams = ['status' => 'archived'];
        if ($searchQuery !== '') {
            $archiveParams['q'] = $searchQuery;
        }
        if ($chatFilter !== '') {
            $archiveParams['chat_request'] = $chatFilter;
        }

        $receivedParams = ['received' => 'me'];
        if ($searchQuery !== '') {
            $receivedParams['q'] = $searchQuery;
        }
        if ($chatFilter !== '') {
            $receivedParams['chat_request'] = $chatFilter;
        }

        $assignedParams = ['assigned' => 'me'];
        if ($searchQuery !== '') {
            $assignedParams['q'] = $searchQuery;
        }
        if ($chatFilter !== '') {
            $assignedParams['chat_request'] = $chatFilter;
        }

        $receiversParams = ['receivers' => 'all'];
        if ($searchQuery !== '') {
            $receiversParams['q'] = $searchQuery;
        }

        $clearParams = [];
        if ($isExplicitStatusFilter) {
            $clearParams['status'] = $statusFilterValue;
        }
        if ($isReceivedView) {
            $clearParams['received'] = 'me';
        }
        if ($isAssignedView) {
            $clearParams['assigned'] = 'me';
        }
        if ($isReceiversView) {
            $clearParams['receivers'] = 'all';
        }
        if ($chatFilter !== '' && ! $isReceiversView) {
            $clearParams['chat_request'] = $chatFilter;
        }

        $pageTitle = $isReceiversView
            ? 'Receivers'
            : ($isArchiveView ? 'Action Taken' : ($isReceivedView ? 'Receive' : ($isAssignedView ? 'Assigned' : 'Service Requests')));
        $pageSubtitle = $isReceiversView
            ? 'Users currently receiving active service requests.'
            : ($isArchiveView ? 'Approved request records with completed action.' : ($isReceivedView ? 'Requests you have received.' : ($isAssignedView ? 'Requests assigned to you.' : 'Track submitted DOH service request forms.')));
        $searchPlaceholder = $isReceiversView
            ? 'Search name, role, or department'
            : 'Search reference, name, office, or system';
    @endphp

    <x-db2-shell
        :title="$pageTitle"
        :subtitle="$pageSubtitle"
    >
        @if (session('status'))
            <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ session('status') }}
            </div>
        @endif

        <div class="mb-4 inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1">
            <a
                href="{{ route('service-requests.index', $activeParams) }}"
                data-srf-section-link
                class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ ! $isArchiveView && ! $isAssignedView && ! $isReceivedView && ! $isReceiversView ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
            >
                Active Requests
            </a>
            <a
                href="{{ route('service-requests.index', $receivedParams) }}"
                data-srf-section-link
                class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $isReceivedView ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
            >
                Receive
            </a>
            <a
                href="{{ route('service-requests.index', $assignedParams) }}"
                data-srf-section-link
                class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $isAssignedView ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
            >
                Assigned
            </a>
            @if ($isSuperAdmin)
                <a
                    href="{{ route('service-requests.index', $receiversParams) }}"
                    data-srf-section-link
                    class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $isReceiversView ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
                >
                    Receivers
                </a>
            @endif
            <a
                href="{{ route('service-requests.index', $archiveParams) }}"
                data-srf-section-link
                class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $isArchiveView ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
            >
                Action Taken
            </a>
        </div>

        <form method="GET" action="{{ route('service-requests.index') }}" class="mb-4 flex flex-wrap items-center gap-2" data-srf-auto-search-form>
            @if ($isExplicitStatusFilter)
                <input type="hidden" name="status" value="{{ $statusFilterValue }}">
            @endif
            @if ($isReceivedView)
                <input type="hidden" name="received" value="me">
            @endif
            @if ($isAssignedView)
                <input type="hidden" name="assigned" value="me">
            @endif
            @if ($isReceiversView)
                <input type="hidden" name="receivers" value="all">
            @endif
            @if ($chatFilter !== '' && ! $isReceiversView)
                <input type="hidden" name="chat_request" value="{{ $chatFilter }}">
            @endif
            <input
                type="text"
                name="q"
                value="{{ $searchQuery }}"
                placeholder="{{ $searchPlaceholder }}"
                class="w-full max-w-md rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                data-srf-auto-search-input
            >
            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700">
                Search
            </button>
            @if ($searchQuery !== '')
                <a
                    href="{{ route('service-requests.index', $clearParams) }}"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100"
                >
                    Clear
                </a>
            @endif
        </form>

        @if ($chatFilter !== '' && ! $isReceiversView)
            <div class="mb-4 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs font-semibold text-sky-800">
                Filter active: Chat request = {{ strtoupper($chatFilter) }}
            </div>
        @endif

        <div data-srf-listing-content>
            <div class="space-y-4">
                @if ($isReceiversView)
                    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full w-full text-sm">
                                <thead class="bg-slate-100 text-xs uppercase tracking-[0.1em] text-slate-600">
                                    <tr>
                                        <th class="px-4 py-3 text-center">Name</th>
                                        <th class="px-4 py-3 text-center">Role</th>
                                        <th class="px-4 py-3 text-center">Department</th>
                                        <th class="px-4 py-3 text-center">Active Requests</th>
                                        <th class="px-4 py-3 text-center">Received Date</th>
                                        <th class="px-4 py-3 text-center">First Assign</th>
                                        <th class="px-4 py-3 text-center">Last Assigned</th>
                                        <th class="px-4 py-3 text-center">Action Taken Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($receiverStats as $receiver)
                                        @php
                                            $lastReceived = $receiver->last_received_at
                                                ? \Illuminate\Support\Carbon::parse($receiver->last_received_at)
                                                : null;
                                            $firstAssigned = $receiver->first_assigned_at
                                                ? \Illuminate\Support\Carbon::parse($receiver->first_assigned_at)
                                                : null;
                                            $lastAssigned = $receiver->last_assigned_at
                                                ? \Illuminate\Support\Carbon::parse($receiver->last_assigned_at)
                                                : null;
                                            $lastActionTaken = $receiver->last_action_taken_at
                                                ? \Illuminate\Support\Carbon::parse($receiver->last_action_taken_at)
                                                : null;
                                            $activeRequests = $receiver->receivedRequests;
                                            $rowCount = max($activeRequests->count(), 1);
                                        @endphp
                                        @if ($activeRequests->isNotEmpty())
                                            @foreach ($activeRequests as $loopIndex => $activeRequest)
                                                @php
                                                    $badgeClass = match($activeRequest->status) {
                                                        'checking' => 'border-sky-300 bg-sky-100 text-sky-800',
                                                        'ongoing'  => 'border-violet-300 bg-violet-100 text-violet-800',
                                                        default    => 'border-amber-300 bg-amber-100 text-amber-800',
                                                    };
                                                @endphp
                                                <tr class="border-t border-slate-200 hover:bg-slate-50">
                                                    <td class="px-4 py-3 text-center font-semibold text-slate-900">{{ $receiver->name }}</td>
                                                    <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->role ?? 'No Role' }}</td>
                                                    <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->department ?? 'N/A' }}</td>
                                                    <td class="px-4 py-3 text-center">
                                                        <span class="inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold {{ $badgeClass }}" title="{{ $activeRequest->application_system_name }}">
                                                            {{ $activeRequest->reference_code }}
                                                        </span>
                                                    </td>
                                                     <td class="px-4 py-3 text-center text-slate-700">
                                                        {{ $activeRequest->received_at ? $activeRequest->received_at->format('M d, g:i A') : 'N/A' }}
                                                    </td>
                                                    <td class="px-4 py-3 text-center text-slate-700 font-medium">
                                                        {{ $activeRequest->assignedByUser ? $activeRequest->assignedByUser->name : 'N/A' }}
                                                    </td>
                                                    <td class="px-4 py-3 text-center text-slate-700 font-medium">
                                                        {{ $activeRequest->assignedUser ? $activeRequest->assignedUser->name : 'N/A' }}
                                                    </td>
                                                    <td class="px-4 py-3 text-center text-slate-700">
                                                        @php
                                                            $actionDate = $activeRequest->ongoing_at ?? $activeRequest->checking_at;
                                                        @endphp
                                                        {{ $actionDate ? $actionDate->format('M d, g:i A') : 'N/A' }}
                                                    </td>
                                                </tr>
                                            @endforeach
                                        @else
                                            <tr class="border-t border-slate-200 hover:bg-slate-50">
                                                <td class="px-4 py-3 text-center font-semibold text-slate-900">{{ $receiver->name }}</td>
                                                <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->role ?? 'No Role' }}</td>
                                                <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->department ?? 'N/A' }}</td>
                                                <td class="px-4 py-3 text-center text-slate-400 text-xs">None</td>
                                                <td class="px-4 py-3 text-center text-slate-700">{{ $lastReceived ? $lastReceived->format('M d, g:i A') : 'N/A' }}</td>
                                                <td class="px-4 py-3 text-center text-slate-700">{{ $lastAssigned ? $lastAssigned->format('M d, g:i A') : 'N/A' }}</td>
                                                <td class="px-4 py-3 text-center text-slate-700">{{ $lastActionTaken ? $lastActionTaken->format('M d, g:i A') : 'N/A' }}</td>
                                            </tr>
                                        @endif
                                    @empty
                                        <tr>
                                            <td colspan="7" class="px-4 py-8 text-center text-slate-500">
                                                No active receivers yet.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                @else
                    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full w-full text-sm">
                                <thead class="bg-slate-100 text-xs uppercase tracking-[0.1em] text-slate-600">
                                    <tr>
                                        @if ($isSuperAdmin && !$isAssignedView)
                                            <th class="px-4 py-3 text-center">Action Taken By</th>
                                        @endif
                                        <th class="px-4 py-3 text-center">Reference</th>
                                        <th class="px-4 py-3 text-center">Contact Person</th>
                                        <th class="px-4 py-3 text-center">Office</th>
                                        <th class="px-4 py-3 text-center">Status</th>
                                        @if ($showAssignSummary)
                                            <th class="px-4 py-3 text-center">Assigned To</th>
                                            <th class="px-4 py-3 text-center">Assigned By</th>
                                        @endif
                                        @if ($isReceivedView)
                                            <th class="px-4 py-3 text-center">Assigned To</th>
                                        @endif
                                        @if ($isAssignedView)
                                            @if ($isSuperAdmin)
                                                <th class="px-4 py-3 text-center">Assigned To</th>
                                            @endif
                                            <th class="px-4 py-3 text-center">Assigned By</th>
                                        @endif
                                        <th class="px-4 py-3 text-center">Request Date</th>
                                        <th class="px-4 py-3 text-center whitespace-nowrap">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($serviceRequests as $serviceRequest)
                                        <tr class="border-t border-slate-200 hover:bg-slate-50">
                                            @if ($isSuperAdmin && !$isAssignedView)
                                                <td class="px-4 py-3 text-center text-slate-700 break-all">
                                                    @if ($serviceRequest->approvedByUser)
                                                        {{ $serviceRequest->approvedByUser->name }} - {{ $serviceRequest->approved_at ? $serviceRequest->approved_at->format('M d, Y') : 'N/A' }}
                                                    @else
                                                        <span class="text-slate-400">—</span>
                                                    @endif
                                                </td>
                                            @endif
                                            <td class="px-4 py-3 text-center font-semibold text-slate-900 break-all">{{ $serviceRequest->reference_code }}</td>
                                            <td class="px-4 py-3 text-center text-slate-700 break-all">
                                                {{ $serviceRequest->contact_last_name }}, {{ $serviceRequest->contact_first_name }} {{ $serviceRequest->contact_middle_name }}
                                            </td>
                                            <td class="px-4 py-3 text-center text-slate-700 break-all">{{ $serviceRequest->office }}</td>
                                            <td class="px-4 py-3 text-center">
                                                @php
                                                    $statusClasses = match ($serviceRequest->status) {
                                                        'checking' => 'border-sky-300 bg-sky-100 text-sky-800',
                                                        'approved' => 'border-emerald-300 bg-emerald-100 text-emerald-800',
                                                        default => 'border-amber-300 bg-amber-100 text-amber-800',
                                                    };
                                                @endphp
                                                <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold uppercase {{ $statusClasses }}">
                                                    {{ $serviceRequest->status }}
                                                </span>
                                            </td>
                                            @if ($showAssignSummary)
                                                <td class="px-4 py-3 text-center text-slate-700">
                                                    @if ($serviceRequest->assignedUser)
                                                        <div class="font-semibold text-slate-900">{{ $serviceRequest->assignedUser->name }}</div>
                                                        <div class="text-xs uppercase tracking-wide text-slate-500">{{ $serviceRequest->assignedUser->role ?? 'No Role' }}</div>
                                                    @else
                                                        <span class="text-slate-400">N/A</span>
                                                    @endif
                                                </td>
                                                <td class="px-4 py-3 text-center text-slate-700">
                                                    @if ($serviceRequest->assignedByUser)
                                                        <div class="font-semibold text-slate-900">{{ $serviceRequest->assignedByUser->name }}</div>
                                                        <div class="text-xs uppercase tracking-wide text-slate-500">{{ $serviceRequest->assignedByUser->role ?? 'No Role' }}</div>
                                                    @else
                                                        <span class="text-slate-400">N/A</span>
                                                    @endif
                                                </td>
                                            @endif
                                            @if ($isReceivedView)
                                                <td class="px-4 py-3 text-center text-slate-700">
                                                    @if ($serviceRequest->assignedUser && (int) ($serviceRequest->assigned_to_user_id ?? 0) !== (int) ($serviceRequest->received_by_user_id ?? 0))
                                                        <div class="font-semibold text-slate-900">{{ $serviceRequest->assignedUser->name }}</div>
                                                        <div class="text-xs uppercase tracking-wide text-slate-500">{{ $serviceRequest->assignedUser->role ?? 'No Role' }}</div>
                                                    @else
                                                        <span class="text-slate-400">N/A</span>
                                                    @endif
                                                </td>
                                            @endif
                                            @if ($isAssignedView)
                                                @if ($isSuperAdmin)
                                                    <td class="px-4 py-3 text-center text-slate-700">
                                                        @if ($serviceRequest->assignedUser)
                                                            <div class="font-semibold text-slate-900">{{ $serviceRequest->assignedUser->name }}</div>
                                                            <div class="text-xs uppercase tracking-wide text-slate-500">{{ $serviceRequest->assignedUser->role ?? 'No Role' }}</div>
                                                        @else
                                                            <span class="text-slate-400">N/A</span>
                                                        @endif
                                                    </td>
                                                @endif
                                                <td class="px-4 py-3 text-center text-slate-700">
                                                    @if ($serviceRequest->assignedByUser)
                                                        <div class="font-semibold text-slate-900">{{ $serviceRequest->assignedByUser->name }}</div>
                                                        <div class="text-xs uppercase tracking-wide text-slate-500">{{ $serviceRequest->assignedByUser->role ?? 'No Role' }}</div>
                                                    @else
                                                        <span class="text-slate-400">N/A</span>
                                                    @endif
                                                </td>
                                            @endif
                                            <td class="px-4 py-3 text-center text-slate-700">{{ $serviceRequest->request_date->format('M d, Y') }}</td>
                                            <td class="px-4 py-3 text-center whitespace-nowrap">
                                                <div class="flex items-center justify-center gap-3">
                                                    @if ($isReceivedView || $isAssignedView || $isArchiveView)
                                                        <a href="{{ route('service-requests.show', ['serviceRequest' => $serviceRequest] + request()->only(['status', 'received', 'assigned', 'receivers', 'q', 'chat_request'])) }}" class="auth-link">Open</a>
                                                         
                                                    @else
                                                        <button
                                                            type="button"
                                                            class="auth-link"
                                                            onclick="openReceiveDialog('{{ route('service-requests.receive', $serviceRequest) }}', @js($serviceRequest->reference_code))"
                                                        >
                                                            Receive
                                                        </button>
                                                    @endif
                                                    @php
                                                        $userRole = Auth::check() ? (Auth::user()->role ?? '') : '';
                                                        $currentUserId = Auth::check() ? (int) Auth::id() : 0;
                                                        $assignedToUserId = (int) ($serviceRequest->assigned_to_user_id ?? 0);
                                                        $canAssign = Auth::check() && ($isReceivedView || $isAssignedView)
                                                            && in_array($userRole, ['admin', 'supervisor', 'technical support'], true)
                                                            && (
                                                                $assignedToUserId === $currentUserId
                                                                || ($assignedToUserId === 0 && (int) ($serviceRequest->received_by_user_id ?? 0) === $currentUserId)
                                                            );
                                                    @endphp
                                                    @if ($canAssign)
                                                        <button type="button" onclick="openAssignDialog({{ $serviceRequest->id }}, '{{ $serviceRequest->reference_code }}')" class="auth-link">Assign</button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="{{ $emptyColspan }}" class="px-4 py-8 text-center text-slate-500">
                                                {{ $isArchiveView ? 'No action taken requests yet.' : 'No service requests yet.' }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    @if ($serviceRequests->hasPages())
                        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
                            <a
                                href="{{ $serviceRequests->previousPageUrl() ?: '#' }}"
                                data-srf-page-link
                                class="rounded-lg border px-4 py-2 text-sm font-semibold {{ $serviceRequests->onFirstPage() ? 'cursor-not-allowed border-slate-200 text-slate-400' : 'border-slate-300 text-slate-700 hover:bg-slate-100' }}"
                                {{ $serviceRequests->onFirstPage() ? 'aria-disabled=true' : '' }}
                            >
                                Previous
                            </a>

                            <p class="text-sm text-slate-600">
                                Showing {{ $serviceRequests->firstItem() }} to {{ $serviceRequests->lastItem() }} of {{ $serviceRequests->total() }}
                            </p>

                            <a
                                href="{{ $serviceRequests->nextPageUrl() ?: '#' }}"
                                data-srf-page-link
                                class="rounded-lg border px-4 py-2 text-sm font-semibold {{ $serviceRequests->hasMorePages() ? 'border-slate-300 text-slate-700 hover:bg-slate-100' : 'cursor-not-allowed border-slate-200 text-slate-400' }}"
                                {{ $serviceRequests->hasMorePages() ? '' : 'aria-disabled=true' }}
                            >
                                Next
                            </a>
                        </div>
                    @endif
                @endif
            </div>
        </div>

        <script>
            (function () {
                const form = document.querySelector('[data-srf-auto-search-form]');
                const input = form ? form.querySelector('[data-srf-auto-search-input]') : null;
                const listingContent = document.querySelector('[data-srf-listing-content]');

                if (!form || !input || !listingContent) {
                    return;
                }

                let debounceTimer = null;
                let activeRequest = null;

                const bindPaginationLinks = function () {
                    listingContent.querySelectorAll('[data-srf-page-link]').forEach(function (link) {
                        link.addEventListener('click', function (event) {
                            const href = link.getAttribute('href') || '';
                            if (href === '' || href === '#') {
                                return;
                            }

                            event.preventDefault();
                            fetchAndRender(href);
                        });
                    });
                };

                const buildSearchUrl = function () {
                    const action = form.getAttribute('action') || window.location.pathname;
                    const url = new URL(action, window.location.origin);
                    const formData = new FormData(form);

                    formData.forEach(function (value, key) {
                        const normalized = String(value).trim();
                        if (normalized !== '') {
                            url.searchParams.set(key, normalized);
                        }
                    });

                    return url.toString();
                };

                const fetchAndRender = async function (url, options) {
                    const settings = options || {};
                    if (activeRequest) {
                        activeRequest.abort();
                    }

                    activeRequest = new AbortController();

                    try {
                        const requestedUrl = new URL(url, window.location.origin);
                        const ajaxUrl = new URL(@json(route('service-requests.ajax')), window.location.origin);
                        ajaxUrl.search = requestedUrl.search;

                        const response = await fetch(ajaxUrl.toString(), {
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest',
                                'Accept': 'application/json',
                            },
                            signal: activeRequest.signal,
                        });

                        if (!response.ok) {
                            return;
                        }

                        const payload = await response.json();
                        const html = String(payload.html || '');
                        const parsed = new DOMParser().parseFromString(html, 'text/html');
                        const nextListing = parsed.querySelector('[data-srf-listing-content]');

                        if (!nextListing) {
                            return;
                        }

                        listingContent.innerHTML = nextListing.innerHTML;
                        bindPaginationLinks();
                        if (settings.updateHistory !== false) {
                            window.history.replaceState({}, '', requestedUrl.pathname + requestedUrl.search);
                        }
                    } catch (error) {
                        if (error && error.name === 'AbortError') {
                            return;
                        }
                    }
                };

                const runSearch = function () {
                    fetchAndRender(buildSearchUrl());
                };

                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    runSearch();
                });

                input.addEventListener('input', function () {
                    window.clearTimeout(debounceTimer);
                    debounceTimer = window.setTimeout(runSearch, 300);
                });

                bindPaginationLinks();
                window.srfRefreshServiceRequestListing = function () {
                    return fetchAndRender(window.location.href, { updateHistory: false });
                };

                const shouldAutoRefresh = @js($enableAutoRefresh);
                window.clearInterval(window.srfServiceRequestListingPollId);
                if (shouldAutoRefresh) {
                    window.srfServiceRequestListingPollId = window.setInterval(function () {
                        const assignDialog = document.getElementById('assign-request-dialog');
                        if (assignDialog && assignDialog.open) {
                            return;
                        }

                        window.srfRefreshServiceRequestListing();
                    }, 30000);
                }
            })();
        </script>

        <!-- Receive Dialog -->
        <dialog id="receive-request-dialog" class="w-full max-w-md rounded-2xl border border-slate-200 p-0 backdrop:bg-slate-900/40">
            <div class="rounded-2xl bg-white p-6 sm:p-8">
                <div class="border-b border-slate-100 pb-4">
                    <h3 class="text-lg font-bold text-slate-900">Receive Request?</h3>
                    <p class="mt-1 text-sm text-slate-600">This request will move to your Receive list.</p>
                    <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-slate-500" id="receive-request-ref">Reference: Loading...</p>
                </div>

                <form id="receive-request-form" method="POST" action="" class="mt-6">
                    @csrf
                    @method('PATCH')

                    <div class="flex justify-end gap-3">
                        <button
                            type="button"
                            class="rounded-lg px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100"
                            onclick="document.getElementById('receive-request-dialog').close()"
                        >
                            Cancel
                        </button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-700 transition">
                            Yes, Receive
                        </button>
                    </div>
                </form>
            </div>
        </dialog>

        <!-- Assign Dialog -->
        <dialog id="assign-request-dialog" class="w-full max-w-2xl rounded-2xl border border-slate-200 p-0 backdrop:bg-slate-900/40" style="overflow: hidden;">
            <div class="flex min-h-[420px] flex-col rounded-2xl bg-white p-6 sm:p-8">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 pb-4">
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">Assign Request</h3>
                        <p class="text-xs text-slate-500 mt-1" id="assign-request-ref">Loading...</p>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-600 transition"
                        onclick="document.getElementById('assign-request-dialog').close()"
                    >
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                    </button>
                </div>

                @php
                    $requestCategoryOptions = [
                        'Admin Works',
                        'Data Encoding',
                        'Database Management',
                        'Forum',
                        'Helpdesk Support',
                        'Meeting',
                        'Monitoring',
                        'Network Management',
                        'Planning',
                        'Reports Generation',
                        'Research Work',
                        'Server Administration',
                        'Symposium',
                        'System Administration',
                        'System Development',
                        'System Implementation',
                        'System Testing and Evaluation (QA)',
                        'Technical Assistance',
                        'Training',
                        'Workshop',
                        'Others',
                    ];
                @endphp
                <form id="assign-request-form" method="POST" action="" class="mt-6 grid gap-5">
                    @csrf
                    @method('PATCH')
                    
                    <div x-data="assignUserSearch()" @assign-dialog-open.window="initUsers($event)" @click.outside="isOpen = false">
                        <label class="auth-label block text-sm font-medium text-slate-700">Assign to User</label>
                        
                        <!-- Dropdown Trigger -->
                        <div class="mt-3">
                            <button
                                type="button"
                                @click="isOpen = !isOpen; $nextTick(() => { if (isOpen) { document.querySelector('.assign-search-input')?.focus(); } })"
                                class="auth-input w-full rounded-lg border-slate-300 shadow-sm focus:border-slate-500 focus:ring-slate-500 sm:text-sm text-left flex items-center justify-between bg-white hover:bg-slate-50 transition"
                            >
                                <span x-text="selectedUserId ? selectedUserName : 'Select user...' " class="text-slate-900"></span>
                                <svg class="h-5 w-5 text-slate-400 transition" :class="{ 'rotate-180': isOpen }" viewBox="0 0 20 20" fill="currentColor">
                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                </svg>
                            </button>

                            <!-- Dropdown List -->
                            <div
                                x-show="isOpen"
                                @click.stop
                                class="mt-1 rounded-lg border border-slate-200 bg-white shadow-lg overflow-hidden"
                                style="display: none;"
                            >
                                <!-- Search Input in Dropdown -->
                                <div class="border-b border-slate-100 p-2" @click.stop>
                                    <input
                                        type="text"
                                        class="assign-search-input w-full rounded px-3 py-2 text-sm border border-slate-200 focus:border-slate-500 focus:outline-none focus:ring-1 focus:ring-slate-500"
                                        x-model="search"
                                        @input="filterUsers()"
                                        @keydown.escape="isOpen = false"
                                        placeholder="Search by name or role..."
                                        autocomplete="off"
                                    />
                                </div>

                                <!-- User Options -->
                                <ul class="overflow-y-auto" style="max-height: 180px;">
                                    <template x-if="filteredUsers.length === 0">
                                        <li class="px-4 py-6 text-center text-sm text-slate-500">
                                            <template x-if="search"><span>No users match your search</span></template>
                                            <template x-if="!search"><span>No users available</span></template>
                                        </li>
                                    </template>

                                    <template x-for="user in filteredUsers" :key="user.id">
                                        <li>
                                            <button
                                                type="button"
                                                @click="selectUser(user); isOpen = false"
                                                class="w-full px-4 py-3 text-left text-sm hover:bg-slate-50 transition flex items-center justify-between border-b border-slate-100 last:border-b-0"
                                                :class="{ 'bg-slate-100': selectedUserId === user.id }"
                                            >
                                                <div>
                                                    <p class="font-medium text-slate-900" x-text="user.name"></p>
                                                    <p class="text-xs text-slate-500" x-text="user.role || 'No Role'"></p>
                                                </div>
                                                <svg x-show="selectedUserId === user.id" class="h-5 w-5 text-teal-600" viewBox="0 0 20 20" fill="currentColor">
                                                    <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" />
                                                </svg>
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </div>

                        <!-- Hidden Select for Form Submission -->
                        <select id="assign_to_user" name="assigned_to_user_id" x-model="selectedUserId" required class="hidden">
                            <option value="" disabled selected>Select user...</option>
                            @forelse ($assignableUsers ?? [] as $user)
                                <option value="{{ $user->id }}">{{ $user->name }}</option>
                            @empty
                            @endforelse
                        </select>

                        <!-- Optional Request Category -->
                        <div x-show="selectedUserId" x-transition.opacity.duration.300ms class="mt-5 border-t border-slate-100 pt-5" style="display: none;">
                            <label class="auth-label block text-sm font-medium text-slate-700">Request Category <span class="text-xs font-normal text-slate-400 ml-1">(Optional)</span></label>
                            <p class="text-xs text-slate-500 mt-1 mb-3">You may optionally classify this request now.</p>
                            <select name="request_category" x-model="selectedCategory" class="auth-input w-full rounded-lg border-slate-300 shadow-sm focus:border-slate-500 focus:ring-slate-500 sm:text-sm bg-white">
                                <option value="">Select Category</option>
                                @foreach ($requestCategoryOptions as $requestCategoryOption)
                                    <option value="{{ $requestCategoryOption }}">{{ $requestCategoryOption }}</option>
                                @endforeach
                            </select>
                            
                            <div x-show="selectedCategory === 'Others'" x-transition class="mt-3" style="display: none;">
                                <input type="text" name="request_category_other" class="auth-input w-full rounded-lg border-slate-300 shadow-sm focus:border-slate-500 focus:ring-slate-500 sm:text-sm bg-white" placeholder="Type custom request category...">
                            </div>
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end gap-3 border-t border-slate-100 pt-5">
                        <button type="button" class="rounded-lg px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100" onclick="document.getElementById('assign-request-dialog').close()">Cancel</button>
                        <button type="submit" class="rounded-lg px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:opacity-90" style="background:#0f766e; color:#fff;">Assign</button>
                    </div>
                </form>
            </div>
        </dialog>

        <script>
            function assignUserSearch() {
                return {
                    isOpen: false,
                    search: '',
                    selectedUserId: '',
                    selectedUserName: '',
                    selectedCategory: '',
                    allUsers: [],
                    filteredUsers: [],

                    initUsers(event) {
                        const users = @json($assignableUsers ?? []);
                        this.allUsers = users.map(u => ({
                            id: u.id,
                            name: u.name,
                            role: u.role || 'No Role'
                        }));
                        this.filteredUsers = this.allUsers;
                        this.search = '';
                        this.selectedUserId = '';
                        this.selectedUserName = '';
                        this.selectedCategory = '';
                        this.isOpen = false;
                    },

                    filterUsers() {
                        const query = this.search.toLowerCase().trim();
                        if (!query) {
                            this.filteredUsers = this.allUsers;
                        } else {
                            this.filteredUsers = this.allUsers.filter(user =>
                                user.name.toLowerCase().includes(query) ||
                                user.role.toLowerCase().includes(query)
                            );
                        }
                    },

                    selectUser(user) {
                        this.selectedUserId = user.id;
                        this.selectedUserName = user.name;
                        this.search = '';
                        this.filterUsers();
                    }
                };
            }

            function openReceiveDialog(action, referenceCode) {
                document.getElementById('receive-request-ref').textContent = 'Reference: ' + referenceCode;
                const form = document.getElementById('receive-request-form');
                form.action = action;
                document.getElementById('receive-request-dialog').showModal();
            }

            function openAssignDialog(requestId, referenceCode) {
                document.getElementById('assign-request-ref').textContent = 'Reference: ' + referenceCode;
                const form = document.getElementById('assign-request-form');
                form.action = '/service-requests/' + requestId + '/assign';
                document.getElementById('assign-request-dialog').showModal();
                
                // Trigger Alpine.js init for the dialog
                const dialog = document.getElementById('assign-request-dialog');
                const event = new CustomEvent('assign-dialog-open');
                window.dispatchEvent(event);
            }

            (function () {
                const form = document.getElementById('assign-request-form');
                const dialog = document.getElementById('assign-request-dialog');

                if (!form || !dialog) {
                    return;
                }

                form.addEventListener('submit', async function (event) {
                    event.preventDefault();

                    const submitButton = form.querySelector('button[type="submit"]');
                    if (submitButton) {
                        submitButton.disabled = true;
                    }

                    try {
                        const response = await fetch(form.action, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            body: new FormData(form),
                        });

                        if (!response.ok) {
                            form.submit();
                            return;
                        }

                        form.reset();
                        dialog.close();

                        if (typeof window.srfRefreshServiceRequestListing === 'function') {
                            await window.srfRefreshServiceRequestListing();
                        }
                    } catch (error) {
                        form.submit();
                    } finally {
                        if (submitButton) {
                            submitButton.disabled = false;
                        }
                    }
                });
            })();
        </script>
    </x-db2-shell>
</x-app-layout>
