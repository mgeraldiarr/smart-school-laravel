<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\SchoolParent;
use App\Models\Student;
use App\Services\QuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Tanya Guru (kontrak API §5a). Percakapan orang lain dianggap tidak ada (404). */
class QuestionController extends Controller
{
    /** Daftar dibatasi ke percakapan terbaru, supaya aplikasi tidak perlu paginasi. */
    private const LIST_LIMIT = 100;

    private const MESSAGE_RULES = ['required', 'string', 'max:1000'];

    private const MESSAGES = [
        'message.required' => 'Tulis pesan terlebih dahulu.',
        'message.max' => 'Pesan maksimal 1000 karakter.',
    ];

    public function __construct(private QuestionService $questions) {}

    // GET /api/parent/teachers?student_id=
    public function teachers(Request $request): JsonResponse
    {
        $validated = $request->validate(['student_id' => 'required|integer']);
        $student = $this->childOf($request, $validated['student_id']);

        return $this->success([
            'teachers' => $this->questions->teachersOf($student),
            'topics' => Question::TOPICS,
        ]);
    }

    // GET /api/questions
    public function index(Request $request): JsonResponse
    {
        $items = Question::ownedBy($request->user())
            ->withUnreadCount($request->user()->role)
            ->with(['student.schoolClass', 'teacher', 'parent', 'latestMessage'])
            // Yang belum selesai selalu di atas.
            ->orderByRaw('CASE WHEN closed_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return $this->success(['items' => $items->map->toApi()]);
    }

    // POST /api/questions (wali)
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|integer',
            'teacher_id' => 'required|integer',
            'topic' => ['required', Rule::in(Question::TOPICS)],
            'message' => self::MESSAGE_RULES,
        ], self::MESSAGES);
        $student = $this->childOf($request, $validated['student_id']);

        if (! $this->questions->teachersOf($student)->contains('id', $validated['teacher_id'])) {
            return $this->error('Guru ini tidak mengajar anak Anda.');
        }

        $question = $this->questions->ask(
            $this->parentOf($request), $student, $validated['teacher_id'], $validated['topic'], $validated['message'],
        );

        return $this->success($this->detail($question), 201);
    }

    // GET /api/questions/{id}
    public function show(Request $request, int $id): JsonResponse
    {
        $question = Question::ownedBy($request->user())->findOrFail($id);
        $this->questions->markRead($question, $request->user());

        return $this->success($this->detail($question));
    }

    // POST /api/questions/{id}/messages
    public function reply(Request $request, int $id): JsonResponse
    {
        $question = Question::ownedBy($request->user())->findOrFail($id);
        $validated = $request->validate(['message' => self::MESSAGE_RULES], self::MESSAGES);

        if ($question->closed_at) {
            return $this->error('Percakapan ini sudah selesai. Buat pertanyaan baru bila masih ada yang ingin dibahas.');
        }

        $this->questions->reply($question, $request->user()->role, $validated['message']);

        return $this->success($this->detail($question), 201);
    }

    // POST /api/questions/{id}/close
    public function close(Request $request, int $id): JsonResponse
    {
        $question = Question::ownedBy($request->user())->findOrFail($id);
        $question->update(['closed_at' => $question->closed_at ?? now()]);

        return $this->success($this->detail($question));
    }

    private function parentOf(Request $request): SchoolParent
    {
        return SchoolParent::where('user_id', $request->user()->id)->firstOrFail();
    }

    private function childOf(Request $request, int $studentId): Student
    {
        $student = $this->parentOf($request)->students()->with('schoolClass.homeroomTeacher.user')->find($studentId);
        abort_if($student === null, 404, 'Data anak tidak ditemukan untuk akun orang tua ini.');

        return $student;
    }

    private function detail(Question $question): array
    {
        $question->load(['student.schoolClass', 'teacher', 'parent', 'messages', 'latestMessage']);

        return $question->toApi() + ['messages' => $question->messages->map->toApi()];
    }

    private function success(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $data], $status);
    }

    private function error(string $message): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], 422);
    }
}
