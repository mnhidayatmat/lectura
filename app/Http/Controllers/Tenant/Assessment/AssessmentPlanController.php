<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Assessment;

use App\Http\Controllers\Concerns\AuthorizesCourseAccess;
use App\Http\Controllers\Concerns\RedirectsToCourseContext;
use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\QuizSession;
use App\Models\Rubric;
use App\Models\RubricCriteria;
use App\Models\RubricLevel;
use App\Models\StudentGroupSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssessmentPlanController extends Controller
{
    use AuthorizesCourseAccess;
    use RedirectsToCourseContext;

    public function overview(): View|RedirectResponse
    {
        if ($redirect = $this->redirectToCourseContext('tenant.assessments.index')) {
            return $redirect;
        }

        $user = auth()->user();
        $tenant = app('current_tenant');

        $courses = Course::whereIn('id', $this->accessibleCourseIds())
            ->with(['assessments', 'learningOutcomes', 'academicTerm'])
            ->withCount(['assessments', 'sections' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('code')
            ->get()
            ->map(function ($course) {
                $totalWeightage = $course->assessments->whereNull('parent_id')->sum('weightage');
                $closCovered = $course->assessments->flatMap(fn ($a) => $a->clos->pluck('id'))->unique()->count();
                $course->cap_weightage = $totalWeightage;
                $course->clos_covered = $closCovered;
                $course->clos_total = $course->learningOutcomes->count();

                return $course;
            });

        return view('tenant.assessments.overview', compact('tenant', 'courses'));
    }

    public function index(string $tenantSlug, Course $course): View
    {
        $this->authorizeCourseAccess($course);

        $tenant = app('current_tenant');
        $course->load(['learningOutcomes']);

        // Load only top-level assessments with their children. scores_count drives
        // the grading-completion indicator on each card (graded students / total).
        // Every count is this semester's students only — the same population as the denominator.
        $rosterIds = $this->currentRosterStudentIds($course);
        $thisSemester = fn ($q) => $q->whereIn('user_id', $rosterIds);
        $assessments = $course->assessments()->topLevel()
            ->withCount(['scores' => $thisSemester])
            ->with([
                'children' => fn ($q) => $q->withCount(['scores' => $thisSemester]),
                'children.clos', 'children.submissions' => $thisSemester,
                'clos', 'items.assessable',
            ])
            ->get();

        // Total enrolled students across the sections this lecturer teaches — the
        // denominator for grading completion (same population the scores page uses).
        $totalStudents = $rosterIds->count();

        // Only top-level assessments contribute to the course total; children are sub-divisions of their parent.
        $totalWeightage = $assessments->sum('weightage');
        $coveredCloIds = $assessments->flatMap(fn ($a) => $a->clos->pluck('id'))
            ->merge($assessments->flatMap(fn ($a) => $a->children->flatMap(fn ($c) => $c->clos->pluck('id'))))
            ->unique();

        $course->setRelation('assessments', $assessments);

        return view('tenant.assessments.index', compact('tenant', 'course', 'totalWeightage', 'coveredCloIds', 'totalStudents'));
    }

    public function create(string $tenantSlug, Course $course, ?Assessment $parent = null): View
    {
        $this->authorizeCourseAccess($course);

        $tenant = app('current_tenant');
        $course->load('learningOutcomes');

        return view('tenant.assessments.create', compact('tenant', 'course', 'parent'));
    }

    /**
     * AJAX endpoint: list StudentGroupSets for a course, used by the assessment
     * create/edit views when "require group submission" is toggled on.
     */
    public function courseGroupSets(string $tenantSlug, Course $course): JsonResponse
    {
        $this->authorizeCourseAccess($course);

        $sets = $course->studentGroupSets()
            ->with(['groups' => fn ($q) => $q->withCount('members')])
            ->where('is_active', true)
            ->latest()
            ->get()
            ->map(fn ($set) => [
                'id' => $set->id,
                'name' => $set->name,
                'type' => $set->type,
                'description' => $set->description,
                'groups_count' => $set->groups->count(),
                'total_members' => $set->groups->sum('members_count'),
            ]);

        return response()->json($sets);
    }

    private function validateAssessmentGroupSet(Request $request, Course $course): void
    {
        if (! $request->boolean('requires_submission') || ! $request->boolean('requires_group_submission')) {
            return;
        }

        if (! $request->filled('student_group_set_id')) {
            throw ValidationException::withMessages([
                'student_group_set_id' => 'Select a group set when requiring group submission.',
            ]);
        }

        $valid = StudentGroupSet::where('id', $request->student_group_set_id)
            ->where('course_id', $course->id)
            ->exists();

        if (! $valid) {
            throw ValidationException::withMessages([
                'student_group_set_id' => 'Selected group set does not belong to this course.',
            ]);
        }
    }

    public function store(Request $request, string $tenantSlug, Course $course): RedirectResponse
    {
        $this->authorizeCourseAccess($course);

        $request->validate([
            'parent_id' => ['nullable', 'exists:assessments,id'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:'.implode(',', Assessment::TYPES)],
            'method' => ['nullable', 'string', 'in:'.implode(',', Assessment::METHODS)],
            'weightage' => ['required', 'numeric', 'min:0', 'max:100'],
            'total_marks' => ['required', 'numeric', 'min:1'],
            'bloom_level' => ['nullable', 'string', 'in:'.implode(',', Assessment::BLOOM_LEVELS)],
            'description' => ['nullable', 'string', 'max:10000'],
            'clo_ids' => ['nullable', 'array'],
            'clo_ids.*' => ['integer', 'exists:course_learning_outcomes,id'],
            'requires_submission' => ['nullable', 'boolean'],
            'notify_students' => ['nullable', 'boolean'],
            'requires_group_submission' => ['nullable', 'boolean'],
            'student_group_set_id' => ['nullable', 'exists:student_group_sets,id'],
            'due_date' => ['nullable', 'date'],
            'instruction_file' => ['nullable', 'file', 'max:25600', 'mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,zip'],
            'answer_scheme_file' => ['nullable', 'file', 'max:25600', 'mimes:pdf'],
            'criteria' => ['nullable', 'array'],
            'criteria.*.title' => ['required_with:criteria', 'string', 'max:255'],
            'criteria.*.description' => ['nullable', 'string', 'max:1000'],
            'criteria.*.max_marks' => ['required_with:criteria', 'numeric', 'min:0'],
            'criteria.*.weightage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'criteria.*.levels' => ['nullable', 'array'],
            'criteria.*.levels.*.label' => ['nullable', 'string', 'max:100'],
            'criteria.*.levels.*.description' => ['nullable', 'string', 'max:500'],
            'criteria.*.levels.*.marks' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->validateAssessmentGroupSet($request, $course);

        $tenant = app('current_tenant');

        // Validate parent if provided
        $parent = null;
        if ($request->filled('parent_id')) {
            $parent = Assessment::find($request->parent_id);
            if (! $parent || $parent->course_id !== $course->id) {
                return back()->withErrors(['parent_id' => 'Invalid parent assessment.'])->withInput();
            }
        }

        $requiresSubmission = $request->boolean('requires_submission');
        $requiresGroupSubmission = $requiresSubmission && $request->boolean('requires_group_submission');

        // Children inherit the parent's status so they're immediately visible to
        // students when the parent is already active/completed.
        $initialStatus = $parent ? $parent->status : 'draft';

        $assessment = Assessment::create([
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'student_group_set_id' => $requiresGroupSubmission ? $request->student_group_set_id : null,
            'parent_id' => $request->parent_id,
            'title' => $request->title,
            'type' => $request->type,
            'method' => $request->method,
            'weightage' => $request->weightage,
            'total_marks' => $request->total_marks,
            'bloom_level' => $request->bloom_level,
            'description' => $request->description,
            'requires_submission' => $requiresSubmission,
            'notify_students' => $request->boolean('notify_students', true),
            'due_date' => $request->due_date,
            'sort_order' => $course->assessments()->count(),
            'status' => $initialStatus,
        ]);

        if ($request->hasFile('instruction_file')) {
            $file = $request->file('instruction_file');
            $assessment->update([
                'instruction_file_path' => $file->store('assessment-instructions', 'uploads'),
                'instruction_file_name' => $file->getClientOriginalName(),
            ]);
        }

        if ($request->hasFile('answer_scheme_file')) {
            $file = $request->file('answer_scheme_file');
            $assessment->update([
                'answer_scheme_path' => $file->store('assessment-answer-schemes', 'uploads'),
                'answer_scheme_filename' => $file->getClientOriginalName(),
            ]);
        }

        if ($request->clo_ids) {
            $assessment->clos()->attach($request->clo_ids);
        }

        $this->syncRubric($assessment, $request->input('criteria'));

        // Redirect child assessments back to the parent's edit page, not the index.
        if ($request->filled('parent_id') && isset($parent)) {
            return redirect()->route('tenant.assessments.edit', [$tenant->slug, $course, $parent])
                ->with('success', 'Child assessment added.');
        }

        // For submission-based assessments, land on the submissions page so the lecturer
        // can see who has submitted (and share the assessment with students right away).
        if ($assessment->requires_submission) {
            return redirect()->route('tenant.assessments.submissions.index', [$tenant->slug, $course, $assessment])
                ->with('success', 'Assessment created. Students can now submit their work.');
        }

        return redirect()->route('tenant.assessments.index', [$tenant->slug, $course])
            ->with('success', 'Assessment added to course plan.');
    }

    public function edit(string $tenantSlug, Course $course, Assessment $assessment): View
    {
        $this->authorizeCourseAccess($course);
        if ($assessment->course_id !== $course->id) {
            abort(403);
        }

        $tenant = app('current_tenant');
        $course->load('learningOutcomes');
        $assessment->load(['clos', 'children', 'parent', 'rubric.criteria.levels']);

        $assignments = $course->hasMany(Assignment::class)->get(['id', 'title']);
        $quizzes = QuizSession::where('lecturer_id', auth()->id())
            ->whereIn('section_id', $this->lecturerSectionIds($course))
            ->get(['id', 'title']);

        return view('tenant.assessments.edit', compact('tenant', 'course', 'assessment', 'assignments', 'quizzes'));
    }

    public function update(Request $request, string $tenantSlug, Course $course, Assessment $assessment): RedirectResponse
    {
        $this->authorizeCourseAccess($course);
        if ($assessment->course_id !== $course->id) {
            abort(403);
        }

        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:'.implode(',', Assessment::TYPES)],
            'method' => ['nullable', 'string', 'in:'.implode(',', Assessment::METHODS)],
            'weightage' => ['required', 'numeric', 'min:0', 'max:100'],
            'total_marks' => ['required', 'numeric', 'min:1'],
            'bloom_level' => ['nullable', 'string', 'in:'.implode(',', Assessment::BLOOM_LEVELS)],
            'description' => ['nullable', 'string', 'max:10000'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Assessment::STATUSES)],
            'clo_ids' => ['nullable', 'array'],
            'clo_ids.*' => ['integer', 'exists:course_learning_outcomes,id'],
            'requires_submission' => ['nullable', 'boolean'],
            'notify_students' => ['nullable', 'boolean'],
            'allow_resubmission' => ['nullable', 'boolean'],
            'requires_group_submission' => ['nullable', 'boolean'],
            'student_group_set_id' => ['nullable', 'exists:student_group_sets,id'],
            'due_date' => ['nullable', 'date'],
            'instruction_file' => ['nullable', 'file', 'max:25600', 'mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,zip'],
            'answer_scheme_file' => ['nullable', 'file', 'max:25600', 'mimes:pdf'],
            'criteria' => ['nullable', 'array'],
            'criteria.*.title' => ['required_with:criteria', 'string', 'max:255'],
            'criteria.*.description' => ['nullable', 'string', 'max:1000'],
            'criteria.*.max_marks' => ['required_with:criteria', 'numeric', 'min:0'],
            'criteria.*.weightage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'criteria.*.levels' => ['nullable', 'array'],
            'criteria.*.levels.*.label' => ['nullable', 'string', 'max:100'],
            'criteria.*.levels.*.description' => ['nullable', 'string', 'max:500'],
            'criteria.*.levels.*.marks' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->validateAssessmentGroupSet($request, $course);

        $requiresSubmission = $request->boolean('requires_submission');
        $requiresGroupSubmission = $requiresSubmission && $request->boolean('requires_group_submission');

        $assessment->update(array_merge(
            $request->only([
                'title', 'type', 'method', 'weightage', 'total_marks',
                'bloom_level', 'description', 'status', 'due_date',
            ]),
            [
                'requires_submission' => $requiresSubmission,
                'notify_students' => $request->boolean('notify_students', $assessment->notify_students),
                'allow_resubmission' => $request->boolean('allow_resubmission', $assessment->allow_resubmission),
                'student_group_set_id' => $requiresGroupSubmission ? $request->student_group_set_id : null,
            ]
        ));

        // Handle instruction file: new upload replaces existing; remove_instruction deletes without replacing.
        if ($request->hasFile('instruction_file')) {
            if ($assessment->instruction_file_path) {
                Storage::disk('uploads')->delete($assessment->instruction_file_path);
            }
            $file = $request->file('instruction_file');
            $assessment->update([
                'instruction_file_path' => $file->store('assessment-instructions', 'uploads'),
                'instruction_file_name' => $file->getClientOriginalName(),
            ]);
        } elseif ($request->boolean('remove_instruction')) {
            if ($assessment->instruction_file_path) {
                Storage::disk('uploads')->delete($assessment->instruction_file_path);
            }
            $assessment->update(['instruction_file_path' => null, 'instruction_file_name' => null]);
        }

        if ($request->hasFile('answer_scheme_file')) {
            if ($assessment->answer_scheme_path) {
                Storage::disk('uploads')->delete($assessment->answer_scheme_path);
            }
            $file = $request->file('answer_scheme_file');
            $assessment->update([
                'answer_scheme_path' => $file->store('assessment-answer-schemes', 'uploads'),
                'answer_scheme_filename' => $file->getClientOriginalName(),
            ]);
        } elseif ($request->boolean('remove_answer_scheme')) {
            if ($assessment->answer_scheme_path) {
                Storage::disk('uploads')->delete($assessment->answer_scheme_path);
            }
            $assessment->update(['answer_scheme_path' => null, 'answer_scheme_filename' => null]);
        }

        $assessment->clos()->sync($request->clo_ids ?? []);

        $this->syncRubric($assessment, $request->input('criteria'));

        return redirect()->route('tenant.assessments.index', [app('current_tenant')->slug, $course])
            ->with('success', 'Assessment updated.');
    }

    public function destroy(string $tenantSlug, Course $course, Assessment $assessment): RedirectResponse
    {
        $this->authorizeCourseAccess($course);
        if ($assessment->course_id !== $course->id) {
            abort(403);
        }

        // Delete instruction file if present
        if ($assessment->instruction_file_path) {
            Storage::disk('uploads')->delete($assessment->instruction_file_path);
        }
        if ($assessment->answer_scheme_path) {
            Storage::disk('uploads')->delete($assessment->answer_scheme_path);
        }

        // If this is a parent assessment, cascade delete children (and their files)
        if ($assessment->isParent()) {
            foreach ($assessment->children as $child) {
                if ($child->instruction_file_path) {
                    Storage::disk('uploads')->delete($child->instruction_file_path);
                }
                if ($child->answer_scheme_path) {
                    Storage::disk('uploads')->delete($child->answer_scheme_path);
                }
                $child->delete();
            }
        }

        $assessment->delete();

        return back()->with('success', 'Assessment removed.');
    }

    public function downloadInstruction(string $tenantSlug, Course $course, Assessment $assessment): StreamedResponse
    {
        if ($assessment->course_id !== $course->id || ! $assessment->instruction_file_path) {
            abort(404);
        }

        if (! Storage::disk('uploads')->exists($assessment->instruction_file_path)) {
            abort(404);
        }

        return Storage::disk('uploads')->download(
            $assessment->instruction_file_path,
            $assessment->instruction_file_name ?? 'instruction'
        );
    }

    public function viewInstruction(string $tenantSlug, Course $course, Assessment $assessment): StreamedResponse
    {
        if ($assessment->course_id !== $course->id || ! $assessment->instruction_file_path) {
            abort(404);
        }

        if (! Storage::disk('uploads')->exists($assessment->instruction_file_path)) {
            abort(404);
        }

        return Storage::disk('uploads')->response($assessment->instruction_file_path, $assessment->instruction_file_name);
    }

    public function downloadAnswerScheme(string $tenantSlug, Course $course, Assessment $assessment): StreamedResponse
    {
        $this->authorizeCourseAccess($course);
        if ($assessment->course_id !== $course->id || ! $assessment->answer_scheme_path) {
            abort(404);
        }

        if (! Storage::disk('uploads')->exists($assessment->answer_scheme_path)) {
            abort(404);
        }

        return Storage::disk('uploads')->download(
            $assessment->answer_scheme_path,
            $assessment->answer_scheme_filename ?? 'answer-scheme.pdf'
        );
    }

    public function viewAnswerScheme(string $tenantSlug, Course $course, Assessment $assessment): StreamedResponse
    {
        $this->authorizeCourseAccess($course);
        if ($assessment->course_id !== $course->id || ! $assessment->answer_scheme_path) {
            abort(404);
        }

        if (! Storage::disk('uploads')->exists($assessment->answer_scheme_path)) {
            abort(404);
        }

        return Storage::disk('uploads')->response($assessment->answer_scheme_path, $assessment->answer_scheme_filename);
    }

    /**
     * Replace the assessment's rubric with the submitted criteria/levels.
     * Passing null or an empty array removes any existing rubric.
     */
    protected function syncRubric(Assessment $assessment, ?array $criteria): void
    {
        $assessment->rubric()?->delete();

        if (empty($criteria)) {
            return;
        }

        $rubric = Rubric::create([
            'assessment_id' => $assessment->id,
            'type' => 'matrix',
        ]);

        foreach (array_values($criteria) as $i => $cData) {
            if (empty($cData['title'])) {
                continue;
            }

            $weightage = $cData['weightage'] ?? null;
            $criterion = RubricCriteria::create([
                'rubric_id' => $rubric->id,
                'title' => $cData['title'],
                'description' => $cData['description'] ?? null,
                'max_marks' => (float) ($cData['max_marks'] ?? 0),
                'weightage' => ($weightage === null || $weightage === '') ? null : (float) $weightage,
                'sort_order' => $i,
            ]);

            foreach (array_values($cData['levels'] ?? []) as $j => $lData) {
                if (empty($lData['label'])) {
                    continue;
                }
                RubricLevel::create([
                    'rubric_criteria_id' => $criterion->id,
                    'label' => $lData['label'],
                    'description' => $lData['description'] ?? null,
                    'marks' => (float) ($lData['marks'] ?? 0),
                    'sort_order' => $j,
                ]);
            }
        }
    }
}
