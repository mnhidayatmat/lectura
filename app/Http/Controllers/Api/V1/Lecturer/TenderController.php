<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Lecturer;

use App\Http\Controllers\Api\V1\Lecturer\Concerns\AuthorizesLecturerAccess;
use App\Http\Controllers\Controller;
use App\Models\TenderGame;
use App\Models\TenderSession;
use App\Services\Tender\TenderFlow;
use App\Services\Tender\TenderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The lecturer's side of the tender game in Lectura Go: follow each session and
 * choose its winner once the Judges' cards are compiled, as on the web session page.
 * Everything else (roster, Judges, review, appeals) stays on the web.
 */
class TenderController extends Controller
{
    use AuthorizesLecturerAccess;

    public function __construct(
        private readonly TenderFlow $flow,
        private readonly TenderPresenter $presenter,
    ) {}

    /** Tender games in the courses I teach, each with its sessions. */
    public function index(): JsonResponse
    {
        $this->ensureLecturer();
        $userId = auth()->id();

        $games = TenderGame::with('course', 'sessions')
            ->when(! $this->isTenantAdmin(), fn ($q) => $q->whereHas('course', fn ($c) => $c
                ->where('lecturer_id', $userId)
                ->orWhereHas('sections.lecturers', fn ($l) => $l->where('user_id', $userId))))
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $games->map(fn (TenderGame $game) => $this->game($game))->values()]);
    }

    public function show(TenderSession $session): JsonResponse
    {
        $this->authorizeTender($session);

        return response()->json(['data' => $this->session($session)]);
    }

    public function decideWinner(Request $request, TenderSession $session): JsonResponse
    {
        $this->authorizeTender($session);
        $data = $request->validate(['winner' => ['required', Rule::in(TenderGame::COMPANIES)]]);

        $this->flow->decideWinner($session, $request->user(), $data['winner']);

        return response()->json([
            'message' => $session->game->companyName($data['winner']).' is your winner. The Leader can announce it now.',
            'data' => $this->session($session->fresh()),
        ]);
    }

    private function authorizeTender(TenderSession $session): void
    {
        $this->ensureLecturer();
        $this->authorizeCourse($session->game->course);
    }

    private function game(TenderGame $game): array
    {
        $standings = $this->flow->standings($game);

        return [
            'id' => $game->id,
            'title' => $game->title,
            'ruleset' => $game->ruleset,
            'course' => ['id' => $game->course->id, 'code' => $game->course->code, 'title' => $game->course->title],
            'companies' => array_map(fn (string $c) => [
                'key' => $c,
                'name' => $game->companyName($c),
                'wins' => $standings['wins'][$c],
            ], TenderGame::COMPANIES),
            'sessions' => $game->sessions->map(fn (TenderSession $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'label' => $s->label(),
                'week' => $s->week,
                'status' => $s->status,
                'winner' => $s->status === 'announced' ? $s->winner : null,
                'decided_winner' => $s->status === 'compiled' ? $s->decided_winner : null,
                'needs_decision' => $s->status === 'compiled' && ! $s->decided_winner,
            ])->values()->all(),
        ];
    }

    private function session(TenderSession $session): array
    {
        $game = $session->game;
        $announced = $session->status === 'announced';
        $sheet = in_array($session->status, ['compiled', 'reconcile', 'announced'], true)
            ? ($announced && $session->result ? $session->result : $this->flow->sheet($session))
            : null;

        return [
            'id' => $session->id,
            'game_id' => $game->id,
            'game_title' => $game->title,
            'course' => ['id' => $game->course->id, 'code' => $game->course->code],
            'code' => $session->code,
            'label' => $session->label(),
            'week' => $session->week,
            'status' => $session->status,
            'rules' => ['judge_slots' => $session->judgeSlots()] + $game->rules()->toArray(),
            'companies' => ['A' => $game->company_a_name, 'B' => $game->company_b_name],
            'judges' => $this->presenter->judgesProgress($session),
            'sheet' => $sheet,
            'decided_winner' => $session->status === 'compiled' ? $session->decided_winner : null,
            'can_decide' => $session->status === 'compiled',
            'winner' => $announced ? $session->winner : null,
            'tie_break' => $announced ? $session->tie_break : null,
            'announced_at' => $session->announced_at?->toIso8601String(),
        ];
    }
}
