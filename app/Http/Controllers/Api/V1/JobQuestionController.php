<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AnswerJobQuestionRequest;
use App\Http\Requests\Api\V1\StoreJobQuestionRequest;
use App\Http\Resources\JobQuestionResource;
use App\Models\JobPost;
use App\Models\JobQuestion;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class JobQuestionController extends Controller
{
    /**
     * Daftar pertanyaan publik untuk sebuah task.
     */
    public function index(Request $request, JobPost $job): AnonymousResourceCollection
    {
        // Draf hanya boleh dilihat pemberi task; pengunjung lain dianggap 404.
        if ($job->status !== JobStatus::Published && $request->user()?->id !== $job->employer_id) {
            abort(404);
        }

        $questions = JobQuestion::where('job_post_id', $job->id)
            ->with(['asker'])
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 50))
            ->withQueryString();

        return JobQuestionResource::collection($questions);
    }

    /**
     * Ajukan pertanyaan baru. Pemberi task tidak boleh bertanya pada task-nya
     * sendiri; semua pengguna aktif lain diperbolehkan.
     */
    public function store(StoreJobQuestionRequest $request, JobPost $job): JsonResponse
    {
        $this->authorize('create', [JobQuestion::class, $job]);

        if ($job->status !== JobStatus::Published) {
            return response()->json(
                ['message' => 'Task ini belum tayang, pertanyaan belum bisa diajukan.'],
                422,
            );
        }

        $question = JobQuestion::create([
            'job_post_id' => $job->id,
            'user_id' => $request->user()->id,
            'question' => $request->validated('question'),
        ]);

        Notification::create([
            'user_id' => $job->employer_id,
            'type' => 'question',
            'title' => 'Pertanyaan baru pada task',
            'body' => 'Ada pertanyaan baru untuk task "'.$job->title.'".',
            'data' => ['question_id' => $question->id, 'job_id' => $job->id],
        ]);

        return response()->json([
            'message' => 'Pertanyaan terkirim.',
            'data' => (new JobQuestionResource($question->load('asker')))->toArray($request),
        ], 201);
    }

    /**
     * Jawab pertanyaan sebagai pemberi task.
     */
    public function answer(
        AnswerJobQuestionRequest $request,
        JobQuestion $question,
    ): JsonResponse {
        $this->authorize('answer', $question);

        $question->update([
            'answer' => $request->validated('answer'),
            'answered_by' => $request->user()->id,
            'answered_at' => now(),
        ]);

        if ($question->job) {
            Notification::create([
                'user_id' => $question->user_id,
                'type' => 'question_answer',
                'title' => 'Pertanyaanmu dijawab',
                'body' => 'Pemberi task menjawab pertanyaanmu pada task "'.$question->job->title.'".',
                'data' => [
                    'question_id' => $question->id,
                    'job_id' => $question->job_post_id,
                    'job_slug' => $question->job->slug,
                ],
            ]);
        }

        return response()->json([
            'message' => 'Jawaban tersimpan.',
            'data' => (new JobQuestionResource($question->fresh()->load('asker')))->toArray($request),
        ]);
    }
}
