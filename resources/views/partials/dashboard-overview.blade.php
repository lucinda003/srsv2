<div class="mx-auto w-full max-w-6xl py-6 space-y-5" data-dashboard-panel-scope>
    @php
        $isSuperAdmin = strtolower(trim((string) (auth()->user()?->role ?? ''))) === 'super admin';
        $receiverStats = $receiverStats ?? collect();
        $receiverSummary = $receiverSummary ?? [
            'total' => 0,
            'received_open' => 0,
            'assigned_open' => 0,
        ];
        $rangeLabels = [
            'all' => 'All',
            'today' => 'Today',
            'week' => 'This Week',
        ];
        $currentRangeLabel = $rangeLabels[$range] ?? 'All';
        $statusRows = [
            ['label' => 'Pending', 'count' => $pendingRequests, 'color' => '#f59e0b'],
            ['label' => 'Checking', 'count' => $checkingRequests, 'color' => '#0ea5e9'],
            ['label' => 'Ongoing', 'count' => $ongoingRequests, 'color' => '#10b981'],
            ['label' => 'Approved', 'count' => $approvedRequests, 'color' => '#a855f7'],
        ];
        $topOfficeCount = (int) (($officeBreakdown ?? collect())->max() ?? 0);
        $topRegionCount = (int) (($regionBreakdown ?? collect())->max() ?? 0);
    @endphp

    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Overview</p>
                <h3 class="mt-1 text-xl font-bold text-slate-900" id="overview-title">Service Request Activity</h3>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                {{-- View Switch Button --}}
                <div class="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1">
                    <button
                        type="button"
                        data-view-switch="activity"
                        class="view-switch-btn rounded-lg px-3 py-1.5 text-sm font-semibold transition bg-slate-900 text-white shadow-sm"
                    >
                        Activity
                    </button>
                    <button
                        type="button"
                        data-view-switch="trends"
                        class="view-switch-btn rounded-lg px-3 py-1.5 text-sm font-semibold transition text-slate-700 hover:bg-slate-100"
                    >
                        Trends
                    </button>
                </div>

                {{-- Time Range Filter (shown only in Activity view) --}}
                <div class="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1" id="time-range-filter">
                    @foreach ($rangeLabels as $key => $label)
                        <a
                            href="{{ route('dashboard', ['range' => $key]) }}"
                            data-dashboard-ajax-link
                            class="rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $range === $key ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-100' }}"
                        >
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Activity View (Default) --}}
        <div id="activity-view">
        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Total ({{ $currentRangeLabel }})</p>
                <p class="mt-1 text-3xl font-bold text-slate-900">{{ number_format($totalRequests) }}</p>
            </div>
            <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-amber-700">Unresolved</p>
                <p class="mt-1 text-3xl font-bold text-slate-900">{{ number_format($unresolvedRequests ?? 0) }}</p>
            </div>
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Today</p>
                <p class="mt-1 text-3xl font-bold text-slate-900">{{ number_format($todayRequests) }}</p>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Active Offices</p>
                <p class="mt-1 text-3xl font-bold text-slate-900">{{ number_format($uniqueOffices) }}</p>
            </div>
        </div>

        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <a href="{{ route('service-requests.index', ['status' => 'pending']) }}" class="rounded-xl border border-slate-200 bg-white p-4 transition hover:-translate-y-0.5 hover:border-amber-300 hover:bg-slate-50 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Pending</p>
                <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($pendingRequests) }}</p>
            </a>
            <a href="{{ route('service-requests.index', ['status' => 'checking']) }}" class="rounded-xl border border-slate-200 bg-white p-4 transition hover:-translate-y-0.5 hover:border-sky-300 hover:bg-slate-50 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Checking</p>
                <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($checkingRequests) }}</p>
            </a>
            <a href="{{ route('service-requests.index', ['status' => 'ongoing']) }}" class="rounded-xl border border-slate-200 bg-white p-4 transition hover:-translate-y-0.5 hover:border-emerald-300 hover:bg-slate-50 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Ongoing</p>
                <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($ongoingRequests) }}</p>
            </a>
            <a href="{{ route('service-requests.index', ['status' => 'approved']) }}" class="rounded-xl border border-slate-200 bg-white p-4 transition hover:-translate-y-0.5 hover:border-purple-300 hover:bg-slate-50 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300">
                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Approved</p>
                <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($approvedRequests) }}</p>
            </a>
        </div>
        </div>{{-- End Activity View --}}

        {{-- Activity Skeleton Loader --}}
        <div id="activity-skeleton" class="hidden">
            <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @for ($i = 0; $i < 4; $i++)
                <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 animate-pulse">
                    <div class="h-3 w-20 bg-slate-300 rounded"></div>
                    <div class="mt-2 h-8 w-16 bg-slate-300 rounded"></div>
                </div>
                @endfor
            </div>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @for ($i = 0; $i < 4; $i++)
                <div class="rounded-xl border border-slate-200 bg-white p-4 animate-pulse">
                    <div class="h-3 w-16 bg-slate-300 rounded"></div>
                    <div class="mt-2 h-7 w-12 bg-slate-300 rounded"></div>
                </div>
                @endfor
            </div>
        </div>

        {{-- Trends View (Hidden by default) --}}
        <div id="trends-view" class="hidden">
            <div class="mt-6">
                {{-- Year Selector Header (Always Visible) --}}
                <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border-2 border-teal-100 bg-gradient-to-r from-teal-50 to-cyan-50 px-5 py-4 shadow-sm">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-teal-700">Analytics Dashboard</p>
                        <p class="mt-0.5 text-sm font-medium text-slate-700">Request volume by application system ({{ $trendsYear ?? now()->year }})</p>
                    </div>
                    <div class="inline-flex items-center gap-3 rounded-lg bg-white px-3 py-2 shadow-sm border border-slate-200">
                        <label for="trends-year-select" class="text-sm font-semibold text-slate-700">
                            <svg class="inline-block w-4 h-4 mr-1 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                            Year:
                        </label>
                        <select 
                            id="trends-year-select" 
                            class="rounded-lg border-2 border-slate-300 bg-white pl-3 pr-10 py-2 text-sm font-bold text-slate-900 shadow-sm hover:border-teal-400 focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200 cursor-pointer transition-colors"
                        >
                            @foreach (($availableYears ?? collect()) as $year)
                                <option value="{{ $year }}" {{ $year == ($trendsYear ?? now()->year) ? 'selected' : '' }}>
                                    {{ $year }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                {{-- Collapse Toggle Button --}}
                <div class="mb-4 flex justify-end">
                    <button 
                        type="button" 
                        id="toggle-trends-header-btn"
                        class="inline-flex items-center gap-2 rounded-lg border-2 border-teal-200 bg-white px-4 py-2 text-sm font-semibold text-teal-700 hover:bg-teal-50 transition-colors shadow-sm"
                    >
                        <svg id="trends-header-icon" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                        <span id="trends-header-btn-text">Hide Statistics</span>
                    </button>
                </div>
                
                {{-- Collapsible Statistics Section --}}
                <div id="trends-header-section">
                {{-- Statistics Summary --}}
                @if (($applicationSystemTrends ?? collect())->isNotEmpty())
                <div class="mb-6">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-xl border border-slate-200 bg-gradient-to-br from-white to-slate-50 p-4 shadow-sm">
                        <div class="flex items-center gap-3">
                            <div class="rounded-lg bg-teal-100 p-3">
                                <svg class="w-6 h-6 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">Total Systems</p>
                                <p class="text-2xl font-bold text-slate-900">{{ $applicationSystemTrends->count() }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-gradient-to-br from-white to-slate-50 p-4 shadow-sm">
                        <div class="flex items-center gap-3">
                            <div class="rounded-lg bg-cyan-100 p-3">
                                <svg class="w-6 h-6 text-cyan-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">Total Requests</p>
                                <p class="text-2xl font-bold text-slate-900">{{ $applicationSystemTrends->sum(fn($m) => array_sum($m)) }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-gradient-to-br from-white to-slate-50 p-4 shadow-sm">
                        <div class="flex items-center gap-3">
                            <div class="rounded-lg bg-emerald-100 p-3">
                                <svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">Active Systems</p>
                                <p class="text-2xl font-bold text-slate-900">{{ $applicationSystemTrends->filter(fn($m) => array_sum($m) > 0)->count() }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-gradient-to-br from-white to-slate-50 p-4 shadow-sm">
                        <div class="flex items-center gap-3">
                            <div class="rounded-lg bg-amber-100 p-3">
                                <svg class="w-6 h-6 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">Most Active</p>
                                <p class="text-sm font-bold text-slate-900 leading-tight">{{ Str::limit($applicationSystemTrends->keys()->first() ?? 'N/A', 40) }}</p>
                            </div>
                        </div>
                    </div>
                </div>
                </div>
                @endif
                </div>{{-- End collapsible section --}}
                
                {{-- Systems Table --}}
                <div class="rounded-xl border border-slate-200 bg-white shadow-sm overflow-hidden">
                    {{-- Search Box --}}
                    <div class="px-4 py-3 bg-slate-50 border-b border-slate-200">
                        <input 
                            type="text" 
                            id="system-search-input"
                            placeholder="Search application system..."
                            class="w-full px-4 py-2 text-sm border-2 border-slate-300 rounded-lg focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200 transition-colors"
                        >
                    </div>
                    
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm" id="systems-table">
                            <thead class="bg-gradient-to-r from-teal-50 to-cyan-50 border-b-2 border-teal-100">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-bold uppercase tracking-wider text-teal-700">#</th>
                                    <th class="px-4 py-3 text-left text-xs font-bold uppercase tracking-wider text-teal-700">Application System</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Jan</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Feb</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Mar</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Apr</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">May</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Jun</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Jul</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Aug</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Sep</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Oct</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Nov</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-teal-700">Dec</th>
                                    <th class="px-4 py-3 text-center text-xs font-bold uppercase tracking-wider text-white bg-teal-600">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200">
                                @forelse (($applicationSystemTrends ?? collect()) as $systemName => $monthlyData)
                                    @php
                                        $totalRequests = array_sum($monthlyData);
                                        $hasRequests = $totalRequests > 0;
                                        $maxInRow = max($monthlyData) ?: 1;
                                    @endphp
                                    <tr class="hover:bg-slate-50 transition-colors {{ $hasRequests ? '' : 'text-slate-400' }}">
                                        <td class="px-4 py-3 text-slate-500 font-medium">{{ $loop->iteration }}</td>
                                        <td class="px-4 py-3 font-semibold {{ $hasRequests ? 'text-slate-900' : 'text-slate-400' }}">
                                            {{ $systemName }}
                                        </td>
                                        @foreach (($monthLabels ?? []) as $month)
                                            @php
                                                $count = $monthlyData[$month] ?? 0;
                                                $isPeak = $count > 0 && $count == $maxInRow;
                                            @endphp
                                            <td class="px-4 py-3 text-center">
                                                @if ($count > 0)
                                                    <span class="inline-flex items-center justify-center rounded-md px-2 py-1 text-xs font-bold {{ $isPeak ? 'bg-cyan-100 text-cyan-700' : 'bg-teal-100 text-teal-700' }}">
                                                        {{ $count }}
                                                    </span>
                                                @else
                                                    <span class="text-slate-300">-</span>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="px-4 py-3 text-center bg-teal-50 border-l-2 border-teal-300">
                                            <span class="inline-flex items-center justify-center min-w-[50px] rounded-md {{ $hasRequests ? 'bg-teal-600 text-white' : 'bg-slate-300 text-slate-800' }} px-3 py-1.5 text-sm font-bold shadow-sm">
                                                {{ $totalRequests }}
                                            </span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="15" class="px-4 py-12 text-center">
                                            <div class="flex flex-col items-center">
                                                <svg class="w-12 h-12 text-slate-300 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                </svg>
                                                <p class="text-sm font-medium text-slate-600">No application systems found</p>
                                                <p class="text-xs text-slate-400 mt-1">Try selecting a different year</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>{{-- End Trends View --}}

        {{-- Trends Skeleton Loader --}}
        <div id="trends-skeleton" class="hidden">
            <div class="mt-6">
                {{-- Header skeleton --}}
                <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border-2 border-slate-200 bg-slate-50 px-5 py-4 animate-pulse">
                    <div class="space-y-2">
                        <div class="h-3 w-32 bg-slate-300 rounded"></div>
                        <div class="h-4 w-48 bg-slate-300 rounded"></div>
                    </div>
                    <div class="h-10 w-32 bg-slate-300 rounded-lg"></div>
                </div>
                
                {{-- Search skeleton --}}
                <div class="mb-4 rounded-xl border border-slate-200 bg-white p-4 animate-pulse">
                    <div class="h-10 w-full bg-slate-200 rounded-lg"></div>
                </div>
                
                {{-- Table skeleton --}}
                <div class="rounded-xl border border-slate-200 bg-white p-4 animate-pulse">
                    <div class="space-y-3">
                        @for ($i = 0; $i < 8; $i++)
                        <div class="flex gap-3">
                            <div class="h-4 w-8 bg-slate-200 rounded"></div>
                            <div class="h-4 flex-1 bg-slate-200 rounded"></div>
                            <div class="h-4 w-12 bg-slate-200 rounded"></div>
                            <div class="h-4 w-12 bg-slate-200 rounded"></div>
                            <div class="h-4 w-12 bg-slate-200 rounded"></div>
                            <div class="h-4 w-16 bg-slate-300 rounded"></div>
                        </div>
                        @endfor
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Switch View JavaScript --}}
    <script>
        // Initialize dashboard functionality - can be called multiple times safely
        (function initializeDashboard() {
            // Trends header section toggle (for Hide/Show Details button)
            const toggleTrendsHeaderBtn = document.getElementById('toggle-trends-header-btn');
            const trendsHeaderSection = document.getElementById('trends-header-section');
            const trendsHeaderIcon = document.getElementById('trends-header-icon');
            const trendsHeaderBtnText = document.getElementById('trends-header-btn-text');
            
            if (toggleTrendsHeaderBtn && trendsHeaderSection) {
                // Remove old listener if exists to prevent duplicates
                const newBtn = toggleTrendsHeaderBtn.cloneNode(true);
                toggleTrendsHeaderBtn.parentNode.replaceChild(newBtn, toggleTrendsHeaderBtn);
                
                // Load saved state - default is HIDDEN
                const headerVisible = localStorage.getItem('trends-header-visible') === 'true';
                if (!headerVisible) {
                    trendsHeaderSection.style.display = 'none';
                    trendsHeaderIcon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />';
                    trendsHeaderBtnText.textContent = 'Show Statistics';
                }
                
                newBtn.addEventListener('click', function() {
                    const isVisible = trendsHeaderSection.style.display !== 'none';
                    
                    if (isVisible) {
                        trendsHeaderSection.style.display = 'none';
                        trendsHeaderIcon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />';
                        trendsHeaderBtnText.textContent = 'Show Statistics';
                        localStorage.setItem('trends-header-visible', 'false');
                    } else {
                        trendsHeaderSection.style.display = '';
                        trendsHeaderIcon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />';
                        trendsHeaderBtnText.textContent = 'Hide Statistics';
                        localStorage.setItem('trends-header-visible', 'true');
                    }
                });
            }
            
            // View switching
            const activityBtn = document.querySelector('[data-view-switch="activity"]');
            const trendsBtn = document.querySelector('[data-view-switch="trends"]');
            const activityView = document.getElementById('activity-view');
            const trendsView = document.getElementById('trends-view');
            const activitySkeleton = document.getElementById('activity-skeleton');
            const trendsSkeleton = document.getElementById('trends-skeleton');
            const overviewTitle = document.getElementById('overview-title');
            const timeRangeFilter = document.getElementById('time-range-filter');
            const dashboardBelowOverview = document.getElementById('dashboard-below-overview');
            const dashboardBelowOverview2 = document.getElementById('dashboard-below-overview-2');
            
            if (!activityBtn || !trendsBtn || !activityView || !trendsView) {
                console.log('ERROR: Required elements not found');
                return;
            }
            
            console.log('Dashboard elements found:', {
                dashboardBelowOverview: !!dashboardBelowOverview,
                dashboardBelowOverview2: !!dashboardBelowOverview2
            });
            
            function showActivity() {
                // Show skeleton immediately
                if (activitySkeleton) activitySkeleton.classList.remove('hidden');
                if (trendsView) trendsView.classList.add('hidden');
                if (trendsSkeleton) trendsSkeleton.classList.add('hidden');
                if (activityView) activityView.classList.add('hidden');
                
                // Update buttons
                newActivityBtn.classList.add('bg-slate-900', 'text-white', 'shadow-sm');
                newActivityBtn.classList.remove('text-slate-700', 'hover:bg-slate-100');
                newTrendsBtn.classList.remove('bg-slate-900', 'text-white', 'shadow-sm');
                newTrendsBtn.classList.add('text-slate-700', 'hover:bg-slate-100');
                
                // Simulate loading delay
                setTimeout(() => {
                    // Hide skeleton, show content
                    if (activitySkeleton) activitySkeleton.classList.add('hidden');
                    if (activityView) activityView.classList.remove('hidden');
                    
                    // Show sections below overview
                    if (dashboardBelowOverview) dashboardBelowOverview.style.display = '';
                    if (dashboardBelowOverview2) dashboardBelowOverview2.style.display = '';
                    
                    // Update title
                    if (overviewTitle) overviewTitle.textContent = 'Service Request Activity';
                    
                    // Show time range filter
                    if (timeRangeFilter) timeRangeFilter.classList.remove('hidden');
                    
                    // Save preference
                    localStorage.setItem('overview-view', 'activity');
                }, 300);
            }
            
            function showTrends() {
                console.log('Switching to Trends view');
                
                // Show skeleton immediately
                if (trendsSkeleton) trendsSkeleton.classList.remove('hidden');
                if (activityView) activityView.classList.add('hidden');
                if (activitySkeleton) activitySkeleton.classList.add('hidden');
                if (trendsView) trendsView.classList.add('hidden');
                
                // Update buttons
                newTrendsBtn.classList.add('bg-slate-900', 'text-white', 'shadow-sm');
                newTrendsBtn.classList.remove('text-slate-700', 'hover:bg-slate-100');
                newActivityBtn.classList.remove('bg-slate-900', 'text-white', 'shadow-sm');
                newActivityBtn.classList.add('text-slate-700', 'hover:bg-slate-100');
                
                // Simulate loading delay
                setTimeout(() => {
                    // Hide skeleton, show content
                    if (trendsSkeleton) trendsSkeleton.classList.add('hidden');
                    if (trendsView) trendsView.classList.remove('hidden');
                    
                    // Hide sections below overview
                    if (dashboardBelowOverview) {
                        console.log('Hiding dashboard-below-overview');
                        dashboardBelowOverview.style.display = 'none';
                    } else {
                        console.log('ERROR: dashboard-below-overview not found!');
                    }
                    
                    if (dashboardBelowOverview2) {
                        console.log('Hiding dashboard-below-overview-2');
                        dashboardBelowOverview2.style.display = 'none';
                    } else {
                        console.log('ERROR: dashboard-below-overview-2 not found!');
                    }
                    
                    // Update title
                    if (overviewTitle) overviewTitle.textContent = 'Application System Trends';
                    
                    // Hide time range filter
                    if (timeRangeFilter) timeRangeFilter.classList.add('hidden');
                    
                    // Save preference
                    localStorage.setItem('overview-view', 'trends');
                }, 300);
            }
            
            // Event listeners - remove old ones first to prevent duplicates
            const newActivityBtn = activityBtn.cloneNode(true);
            activityBtn.parentNode.replaceChild(newActivityBtn, activityBtn);
            const newTrendsBtn = trendsBtn.cloneNode(true);
            trendsBtn.parentNode.replaceChild(newTrendsBtn, trendsBtn);
            
            newActivityBtn.addEventListener('click', showActivity);
            newTrendsBtn.addEventListener('click', showTrends);
            
            // Restore saved preference (only if explicitly set to 'trends')
            // Default is always Activity view
            const savedView = localStorage.getItem('overview-view');
            if (savedView === 'trends') {
                showTrends();
            } else {
                // Ensure Activity view is properly shown on load
                showActivity();
            }
            
            // Year selector change handler
            const yearSelect = document.getElementById('trends-year-select');
            if (yearSelect) {
                const newYearSelect = yearSelect.cloneNode(true);
                yearSelect.parentNode.replaceChild(newYearSelect, yearSelect);
                
                newYearSelect.addEventListener('change', function() {
                    const selectedYear = this.value;
                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.set('trends_year', selectedYear);
                    
                    // Reload page with new year parameter
                    window.location.href = currentUrl.toString();
                });
            }
            
            // System search functionality
            const searchInput = document.getElementById('system-search-input');
            const systemsTable = document.getElementById('systems-table');
            
            if (searchInput && systemsTable) {
                const tableBody = systemsTable.querySelector('tbody');
                
                searchInput.addEventListener('input', function() {
                    const searchTerm = this.value.toLowerCase().trim();
                    const rows = tableBody.querySelectorAll('tr');
                    let visibleCount = 0;
                    
                    rows.forEach(row => {
                        // Skip empty state row
                        if (row.querySelector('td[colspan]')) {
                            return;
                        }
                        
                        const systemName = row.querySelector('td:nth-child(2)');
                        if (systemName) {
                            const text = systemName.textContent.toLowerCase();
                            if (text.includes(searchTerm)) {
                                row.style.display = '';
                                visibleCount++;
                            } else {
                                row.style.display = 'none';
                            }
                        }
                    });
                    
                    // Show "no results" message if needed
                    let noResultsRow = tableBody.querySelector('.no-results-row');
                    if (visibleCount === 0 && searchTerm !== '') {
                        if (!noResultsRow) {
                            noResultsRow = document.createElement('tr');
                            noResultsRow.className = 'no-results-row';
                            noResultsRow.innerHTML = `
                                <td colspan="15" class="px-4 py-12 text-center">
                                    <div class="flex flex-col items-center">
                                        <svg class="w-12 h-12 text-slate-300 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                        </svg>
                                        <p class="text-sm font-medium text-slate-600">No systems found</p>
                                        <p class="text-xs text-slate-400 mt-1">Try a different search term</p>
                                    </div>
                                </td>
                            `;
                            tableBody.appendChild(noResultsRow);
                        }
                        noResultsRow.style.display = '';
                    } else if (noResultsRow) {
                        noResultsRow.style.display = 'none';
                    }
                });
            }
        })(); // End of initializeDashboard IIFE
        
        // Call on DOMContentLoaded for initial page load
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeDashboard);
        } else {
            // DOM already loaded (AJAX navigation case)
            initializeDashboard();
        }
    </script>

    <div class="grid gap-4 lg:grid-cols-3" id="dashboard-below-overview">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2" data-dashboard-left-content="needs-attention">
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-semibold text-slate-900">Needs Attention</h3>
                <a href="{{ route('service-requests.index') }}" class="auth-link">View all</a>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-[0.1em] text-slate-600">
                        <tr>
                            <th class="py-2 pe-4">Reference</th>
                            <th class="py-2 pe-4">Office</th>
                            <th class="py-2 pe-4">Status</th>
                            <th class="py-2 pe-4">Open Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (($needsAttentionRequests ?? collect()) as $request)
                            @php
                                $currentUserId = (int) (auth()->id() ?? 0);
                                $isSuperAdmin = strtolower(trim((string) (auth()->user()?->role ?? ''))) === 'super admin';
                                $canOpen = $isSuperAdmin
                                    || ((int) ($request->received_by_user_id ?? 0) === $currentUserId
                                        && (string) $request->status !== 'approved');
                                $ageBase = $request->checking_at ?? $request->pending_at ?? $request->created_at;
                                $statusClasses = match ($request->status) {
                                    'checking' => 'border-sky-300 bg-sky-100 text-sky-800',
                                    default => 'border-amber-300 bg-amber-100 text-amber-800',
                                };
                                $openTimeLabel = $ageBase
                                    ? ($request->status === 'checking' ? 'Checking for ' : 'No checking for ') . $ageBase->diffForHumans(null, true)
                                    : 'N/A';
                            @endphp
                            <tr class="border-t border-slate-200/90 hover:bg-slate-50">
                                <td class="py-3 pe-4 font-semibold text-slate-900 whitespace-nowrap">
                                    @if ($canOpen)
                                        <a href="{{ route('service-requests.show', $request) }}" class="auth-link">{{ $request->reference_code }}</a>
                                    @else
                                        <span>{{ $request->reference_code }}</span>
                                    @endif
                                </td>
                                <td class="py-3 pe-4 text-slate-700">{{ $request->office }}</td>
                                <td class="py-3 pe-4">
                                    <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold uppercase {{ $statusClasses }}">
                                        {{ $request->status }}
                                    </span>
                                </td>
                                <td class="py-3 pe-4 text-slate-700 whitespace-nowrap">{{ $openTimeLabel }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-6 text-center text-slate-500">No pending or checking requests.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($isSuperAdmin)
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2 hidden" data-dashboard-left-content="receivers-list">
                <div class="flex items-center justify-between gap-2 mb-4">
                    <h3 class="text-base font-semibold text-slate-900">Recent Receivers</h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full w-full text-sm">
                        <thead class="bg-slate-100 text-xs uppercase tracking-[0.1em] text-slate-600">
                            <tr>
                                <th class="px-4 py-3 text-center">Name</th>
                                <th class="px-4 py-3 text-center">Role</th>
                                <th class="px-4 py-3 text-center">Department</th>
                                <th class="px-4 py-3 text-center">Received</th>
                                <th class="px-4 py-3 text-center">First Assign</th>
                                <th class="px-4 py-3 text-center">Last Assigned</th>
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
                                @endphp
                                <tr class="border-t border-slate-200 hover:bg-slate-50">
                                    <td class="px-4 py-3 text-center font-semibold text-slate-900">{{ $receiver->name }}</td>
                                    <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->role ?? 'No Role' }}</td>
                                    <td class="px-4 py-3 text-center text-slate-700 uppercase">{{ $receiver->department ?? 'N/A' }}</td>
                                    <td class="px-4 py-3 text-center text-slate-700">
                                        {{ $lastReceived ? $lastReceived->format('M d, Y g:i A') : 'N/A' }}
                                    </td>
                                    <td class="px-4 py-3 text-center text-slate-700">
                                        {{ $firstAssigned ? $firstAssigned->format('M d, Y g:i A') : 'N/A' }}
                                    </td>
                                    <td class="px-4 py-3 text-center text-slate-700">
                                        {{ $lastAssigned ? $lastAssigned->format('M d, Y g:i A') : 'N/A' }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-slate-500">
                                        No active receivers yet.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="space-y-4" data-dashboard-panel-root>
            @if ($isSuperAdmin)
                <div class="flex items-center justify-between rounded-xl border border-slate-200 bg-white px-3 py-2">
                    <div>
                        <p class="text-[10px] font-semibold uppercase tracking-[0.1em] text-slate-500">Side Panel</p>
                        <p class="text-xs text-slate-500">Switch view</p>
                    </div>
                    <div class="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1">
                        <button
                            type="button"
                            data-dashboard-panel-tab="snapshot"
                            aria-pressed="true"
                            class="rounded-lg px-3 py-1.5 text-xs font-semibold bg-slate-900 text-white shadow-sm"
                        >
                            Snapshot
                        </button>
                        <button
                            type="button"
                            data-dashboard-panel-tab="receivers"
                            aria-pressed="false"
                            class="rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                        >
                            Receivers
                        </button>
                    </div>
                </div>

                <div class="space-y-4 hidden" data-dashboard-panel-content="receivers">
                    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-base font-semibold text-slate-900">Recent Receivers</h3>
                                <p class="text-xs text-slate-500">Users with active received requests</p>
                            </div>
                            <span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-600">
                                {{ $receiverSummary['total'] ?? 0 }}
                            </span>
                        </div>
                        <div class="mt-4 space-y-3">
                            @forelse ($receiverStats->take(4) as $receiver)
                                @php
                                    $lastReceived = $receiver->last_received_at
                                        ? \Illuminate\Support\Carbon::parse($receiver->last_received_at)
                                        : null;
                                @endphp
                                <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3 last:border-b-0 last:pb-0">
                                    <div>
                                        <div class="text-sm font-semibold text-slate-900">{{ $receiver->name }}</div>
                                        <div class="text-xs uppercase tracking-wide text-slate-500">{{ $receiver->role ?? 'No Role' }}</div>
                                        @if ($lastReceived)
                                            <div class="mt-1 text-xs text-slate-500">Last: {{ $lastReceived->format('M d, g:i A') }}</div>
                                        @endif
                                    </div>
                                    <div class="text-right">
                                        <div class="text-sm font-semibold text-slate-900">{{ $receiver->received_open_count ?? 0 }}</div>
                                        <div class="text-[10px] uppercase tracking-wide text-slate-500">Received</div>
                                    </div>
                                </div>
                            @empty
                                <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                    No active receivers yet.
                                </div>
                            @endforelse
                        </div>
                        <a
                            href="{{ route('service-requests.index', ['receivers' => 'all']) }}"
                            class="mt-4 inline-flex items-center text-sm font-semibold text-slate-700 hover:text-slate-900"
                        >
                            View all receivers
                        </a>
                    </div>

                    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h3 class="text-base font-semibold text-slate-900">Open workload</h3>
                        <div class="mt-4 grid grid-cols-2 gap-3">
                            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Received</p>
                                <p class="mt-1 text-2xl font-bold text-slate-900">{{ $receiverSummary['received_open'] ?? 0 }}</p>
                            </div>
                            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                                <p class="text-[11px] font-semibold uppercase tracking-[0.1em] text-slate-500">Assigned</p>
                                <p class="mt-1 text-2xl font-bold text-slate-900">{{ $receiverSummary['assigned_open'] ?? 0 }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            <div class="space-y-4" data-dashboard-panel-content="snapshot">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h3 class="text-base font-semibold text-slate-900">Status Snapshot</h3>
                    <div class="mt-3 space-y-3 text-sm text-slate-700">
                        @foreach ($statusRows as $row)
                            @php
                                $ratePrecise = $totalRequests > 0 ? (($row['count'] / $totalRequests) * 100) : 0;
                                $rate = (int) round($ratePrecise);
                                $barWidth = $row['count'] > 0 ? min(max($ratePrecise, 4), 100) : 0;
                            @endphp
                            <div>
                                <div class="flex items-center justify-between">
                                    <span>{{ $row['label'] }}</span>
                                    <span class="font-semibold">{{ number_format($row['count']) }} ({{ $rate }}%)</span>
                                </div>
                                <div class="mt-1 h-2 rounded-full bg-slate-100">
                                    <div class="h-2 rounded-full" style="width: {{ number_format($barWidth, 2, '.', '') }}%; background-color: {{ $row['color'] }};"></div>
                                </div>
                            </div>
                        @endforeach
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                            Unresolved requests: <span class="font-semibold text-slate-800">{{ number_format($unresolvedRequests ?? 0) }}</span><br>
                            Request messages: <span class="font-semibold text-slate-800">{{ number_format($requestMessages ?? 0) }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-3" id="dashboard-below-overview-2">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-semibold text-slate-900">Recent Service Requests</h3>
                <a href="{{ route('service-requests.index') }}" class="auth-link">View all</a>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-[0.1em] text-slate-600">
                        <tr>
                            <th class="py-2 pe-4">Reference</th>
                            <th class="py-2 pe-4">Office</th>
                            <th class="py-2 pe-4">Contact Person</th>
                            <th class="py-2 pe-4">Status</th>
                            <th class="py-2 pe-4">Submitted</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentRequests as $request)
                            @php
                                $currentUserId = (int) (auth()->id() ?? 0);
                                $isSuperAdmin = strtolower(trim((string) (auth()->user()?->role ?? ''))) === 'super admin';
                                $canOpen = $isSuperAdmin
                                    || ((int) ($request->received_by_user_id ?? 0) === $currentUserId
                                        && (string) $request->status !== 'approved');
                                $statusClasses = match ($request->status) {
                                    'checking' => 'border-sky-300 bg-sky-100 text-sky-800',
                                    'approved' => 'border-emerald-300 bg-emerald-100 text-emerald-800',
                                    'rejected' => 'border-rose-300 bg-rose-100 text-rose-800',
                                    default => 'border-amber-300 bg-amber-100 text-amber-800',
                                };
                            @endphp
                            <tr class="border-t border-slate-200/90 hover:bg-slate-50">
                                <td class="py-3 pe-4 font-semibold text-slate-900 whitespace-nowrap">
                                    @if ($canOpen)
                                        <a href="{{ route('service-requests.show', $request) }}" class="auth-link">{{ $request->reference_code }}</a>
                                    @else
                                        <span class="text-slate-900">{{ $request->reference_code }}</span>
                                    @endif
                                </td>
                                <td class="py-3 pe-4 text-slate-700">{{ $request->office }}</td>
                                <td class="py-3 pe-4 text-slate-700">{{ $request->contact_last_name }}, {{ $request->contact_first_name }}</td>
                                <td class="py-3 pe-4">
                                    <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold uppercase {{ $statusClasses }}">
                                        {{ $request->status }}
                                    </span>
                                </td>
                                <td class="py-3 pe-4 text-slate-700">{{ $request->created_at->format('M d, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="py-6 text-center text-slate-500">No requests yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="space-y-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-base font-semibold text-slate-900">Requests By Office</h3>
                <div class="mt-3 space-y-3 text-sm text-slate-700">
                    @forelse (($officeBreakdown ?? collect()) as $office => $count)
                        @php
                            $officeWidth = $topOfficeCount > 0 ? (($count / $topOfficeCount) * 100) : 0;
                        @endphp
                        <div>
                            <div class="flex items-start justify-between gap-3">
                                <span class="leading-snug">{{ $office }}</span>
                                <span class="font-semibold">{{ number_format($count) }}</span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100">
                                <div class="h-2 rounded-full bg-teal-600" style="width: {{ number_format($officeWidth, 2, '.', '') }}%;"></div>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                            No office activity yet.
                        </div>
                    @endforelse
                </div>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-base font-semibold text-slate-900">Requests By Region</h3>
                <div class="mt-3 space-y-3 text-sm text-slate-700">
                    @forelse (($regionBreakdown ?? collect()) as $region => $count)
                        @php
                            $regionWidth = $topRegionCount > 0 ? (($count / $topRegionCount) * 100) : 0;
                        @endphp
                        <div>
                            <div class="flex items-start justify-between gap-3">
                                <span class="leading-snug">{{ $region }}</span>
                                <span class="font-semibold">{{ number_format($count) }}</span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100">
                                <div class="h-2 rounded-full bg-indigo-600" style="width: {{ number_format($regionWidth, 2, '.', '') }}%;"></div>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                            No region activity yet.
                        </div>
                    @endforelse
                </div>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-base font-semibold text-slate-900">Recent Activities</h3>
                    <a href="{{ route('service-requests.chat-requests') }}" class="auth-link text-xs">View all</a>
                </div>

                <div class="mt-3 space-y-2">
                    @forelse (($recentChatRequests ?? collect())->take(4) as $activity)
                        @php
                            $chatActivityStatus = strtolower((string) ($activity->contact_chat_status ?? 'pending'));
                            $activityStatusClass = match ($chatActivityStatus) {
                                'accepted' => 'bg-emerald-100 text-emerald-700',
                                'rejected' => 'bg-rose-100 text-rose-700',
                                default => 'bg-amber-100 text-amber-700',
                            };
                            $requestedAt = $activity->contact_chat_requested_at ?? $activity->updated_at;
                        @endphp
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-mono text-xs text-slate-800">{{ $activity->reference_code }}</span>
                                <span class="rounded-full px-2 py-1 text-[10px] font-semibold uppercase {{ $activityStatusClass }}">
                                    {{ $chatActivityStatus }}
                                </span>
                            </div>
                            <p class="mt-1 text-xs text-slate-600">{{ $activity->office }} | {{ $requestedAt ? $requestedAt->format('M d, Y g:i A') : 'N/A' }}</p>
                        </div>
                    @empty
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                            No recent chat activities yet.
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    (function () {
        const scope = document.querySelector('[data-dashboard-panel-scope]');
        if (!scope || scope.dataset.dashboardPanelBound === 'true') {
            return;
        }

        const root = scope.querySelector('[data-dashboard-panel-root]');
        if (!root) {
            return;
        }

        const tabButtons = Array.from(root.querySelectorAll('[data-dashboard-panel-tab]'));
        const panels = Array.from(root.querySelectorAll('[data-dashboard-panel-content]'));
        const leftContents = Array.from(document.querySelectorAll('[data-dashboard-left-content]'));
        
        if (tabButtons.length === 0 || panels.length === 0) {
            return;
        }

        scope.dataset.dashboardPanelBound = 'true';

        const switchButton = scope.querySelector('[data-dashboard-panel-switch]');
        const switchTrack = switchButton ? switchButton.querySelector('[data-dashboard-panel-switch-track]') : null;
        const switchThumb = switchButton ? switchButton.querySelector('[data-dashboard-panel-switch-thumb]') : null;

        const setSwitchState = function (isActive) {
            if (!switchButton || !switchTrack || !switchThumb) {
                return;
            }

            switchButton.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            switchButton.classList.toggle('bg-slate-900', isActive);
            switchButton.classList.toggle('text-white', isActive);
            switchButton.classList.toggle('border-slate-900', isActive);
            switchButton.classList.toggle('hover:bg-slate-800', isActive);
            switchButton.classList.toggle('bg-white', !isActive);
            switchButton.classList.toggle('text-slate-700', !isActive);
            switchButton.classList.toggle('border-slate-200', !isActive);
            switchButton.classList.toggle('hover:bg-slate-100', !isActive);

            switchTrack.classList.toggle('bg-emerald-500', isActive);
            switchTrack.classList.toggle('bg-slate-200', !isActive);
            switchThumb.classList.toggle('translate-x-3', isActive);
        };

        const setActiveTab = function (target) {
            // Toggle right sidebar panels
            panels.forEach(function (panel) {
                const isActive = panel.dataset.dashboardPanelContent === target;
                panel.classList.toggle('hidden', !isActive);
            });

            // Toggle left column content
            leftContents.forEach(function (content) {
                const shouldShow = (target === 'snapshot' && content.dataset.dashboardLeftContent === 'needs-attention') ||
                                   (target === 'receivers' && content.dataset.dashboardLeftContent === 'receivers-list');
                content.classList.toggle('hidden', !shouldShow);
            });

            // Update tab button states
            tabButtons.forEach(function (button) {
                const isActive = button.dataset.dashboardPanelTab === target;
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                button.classList.toggle('bg-slate-900', isActive);
                button.classList.toggle('text-white', isActive);
                button.classList.toggle('shadow-sm', isActive);
                button.classList.toggle('text-slate-700', !isActive);
                button.classList.toggle('hover:bg-slate-100', !isActive);
            });

            setSwitchState(target === 'receivers');
        };

        let initialTab = 'snapshot';
        const pressedButton = tabButtons.find(function (button) {
            return button.getAttribute('aria-pressed') === 'true';
        });
        if (pressedButton) {
            initialTab = pressedButton.dataset.dashboardPanelTab || initialTab;
        }

        if (switchButton && switchButton.getAttribute('aria-pressed') === 'true') {
            initialTab = 'receivers';
        }

        setActiveTab(initialTab);

        tabButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                setActiveTab(button.dataset.dashboardPanelTab);
            });
        });

        if (switchButton) {
            switchButton.addEventListener('click', function () {
                const isActive = switchButton.getAttribute('aria-pressed') === 'true';
                setActiveTab(isActive ? 'snapshot' : 'receivers');
            });
        }
    })();
</script>
