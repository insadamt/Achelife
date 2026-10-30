<?php

// Serves module data for a user-owned selected Season; depends on Season synchronization and view factories to expose historical corrections.

namespace App\Http\Controllers;

use App\Actions\Seasons\ResolveUserSeasonCycle;
use App\Models\Law;
use App\Services\Calendar\UserCalendar;
use App\Support\Constitution\ConstitutionViewDataFactory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConstitutionController extends Controller
{
    public function index(
        Request $request,
        ResolveUserSeasonCycle $resolveUserSeasonCycle,
        ConstitutionViewDataFactory $viewDataFactory,
        UserCalendar $calendar,
    ): Response {
        $today = $calendar->today($request->user());
        $cycle = $resolveUserSeasonCycle->execute($request->user(), $today);
        $displaySeason = $cycle->activeSeason ?? $cycle->latestSeason;
        $seasons = $request->user()->seasons()->orderByDesc('season_number')->get();
        if ($request->filled('season')) {
            $displaySeason = $seasons->firstWhere('id', $request->integer('season')) ?? abort(404);
        }
        $laws = $request->user()->laws()
            ->whereNull('archived_at')
            ->withCount('violations')
            ->with(['violations' => fn ($query) => $query
                ->where('season_id', $displaySeason->id)
                ->orderBy('violation_date')
                ->orderBy('created_at')
                ->orderBy('id')])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Law $law) => $viewDataFactory->makeActiveLaw($law));
        $seasonViolations = $request->user()->violations()
            ->where('season_id', $displaySeason->id)
            ->get(['penalty_sp']);

        return Inertia::render('constitution/Index', [
            'today' => $today->toDateString(),
            'currentSeason' => [
                'id' => $displaySeason->id,
                'number' => $displaySeason->season_number,
                'startDate' => $displaySeason->start_date->toDateString(),
                'endDate' => $displaySeason->end_date->toDateString(),
                'seasonPoints' => $displaySeason->season_points,
            ],
            'summary' => [
                'violationCount' => $seasonViolations->count(),
                'spLost' => abs($seasonViolations->sum('penalty_sp')),
            ],
            'seasons' => $seasons->map(fn ($season) => ['id' => $season->id, 'number' => $season->season_number]),
            'laws' => $laws,
            'intermission' => $cycle->activeSeason === null,
        ]);
    }

    public function archived(Request $request, ConstitutionViewDataFactory $viewDataFactory): Response
    {
        $laws = $request->user()->laws()
            ->whereNotNull('archived_at')
            ->withCount('violations')
            ->latest('archived_at')
            ->get()
            ->map(fn (Law $law) => $viewDataFactory->makeArchivedLaw($law));

        return Inertia::render('constitution/Archived', ['laws' => $laws]);
    }
}
