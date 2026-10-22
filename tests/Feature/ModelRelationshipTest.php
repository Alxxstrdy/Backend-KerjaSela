<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\City;
use App\Models\EmployerProfile;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\OrderSubmission;
use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Menjaga agar setiap relasi menunjuk ke kolom foreign key yang benar.
 * Relasi hasMany/hasOne di Laravel menurunkan nama FK dari nama model induk,
 * sehingga kolom seperti job_id WAJIB ditulis eksplisit.
 */
class ModelRelationshipTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: object, 1: string, 2: string}>
     */
    public static function relationProvider(): array
    {
        return [
            'user.workerProfile' => [User::class, 'workerProfile', 'user_id'],
            'user.employerProfile' => [User::class, 'employerProfile', 'user_id'],
            'user.jobPosts' => [User::class, 'jobPosts', 'employer_id'],
            'user.applications' => [User::class, 'applications', 'worker_id'],
            'user.ordersAsWorker' => [User::class, 'ordersAsWorker', 'worker_id'],
            'user.ordersAsEmployer' => [User::class, 'ordersAsEmployer', 'employer_id'],
            'user.notifications' => [User::class, 'notifications', 'user_id'],
            'workerProfile.user' => [WorkerProfile::class, 'user', 'user_id'],
            'workerProfile.city' => [WorkerProfile::class, 'city', 'city_id'],
            'employerProfile.user' => [EmployerProfile::class, 'user', 'user_id'],
            'employerProfile.city' => [EmployerProfile::class, 'city', 'city_id'],
            'category.parent' => [Category::class, 'parent', 'parent_id'],
            'category.children' => [Category::class, 'children', 'parent_id'],
            'category.jobPosts' => [Category::class, 'jobPosts', 'category_id'],
            'city.workerProfiles' => [City::class, 'workerProfiles', 'city_id'],
            'city.employerProfiles' => [City::class, 'employerProfiles', 'city_id'],
            'city.jobPosts' => [City::class, 'jobPosts', 'city_id'],
            'jobPost.employer' => [JobPost::class, 'employer', 'employer_id'],
            'jobPost.category' => [JobPost::class, 'category', 'category_id'],
            'jobPost.city' => [JobPost::class, 'city', 'city_id'],
            'jobPost.applications' => [JobPost::class, 'applications', 'job_id'],
            'jobPost.orders' => [JobPost::class, 'orders', 'job_id'],
            'jobApplication.job' => [JobApplication::class, 'job', 'job_id'],
            'jobApplication.worker' => [JobApplication::class, 'worker', 'worker_id'],
            'jobApplication.order' => [JobApplication::class, 'order', 'application_id'],
            'order.job' => [Order::class, 'job', 'job_id'],
            'order.application' => [Order::class, 'application', 'application_id'],
            'order.worker' => [Order::class, 'worker', 'worker_id'],
            'order.employer' => [Order::class, 'employer', 'employer_id'],
            'order.submissions' => [Order::class, 'submissions', 'order_id'],
            'order.statusHistories' => [Order::class, 'statusHistories', 'order_id'],
            'orderSubmission.order' => [OrderSubmission::class, 'order', 'order_id'],
            'orderSubmission.worker' => [OrderSubmission::class, 'worker', 'worker_id'],
            'orderStatusHistory.order' => [OrderStatusHistory::class, 'order', 'order_id'],
            'orderStatusHistory.actor' => [OrderStatusHistory::class, 'actor', 'actor_id'],
            'notification.user' => [Notification::class, 'user', 'user_id'],
        ];
    }

    /**
     * @param  class-string  $modelClass
     */
    #[DataProvider('relationProvider')]
    public function test_relation_uses_expected_foreign_key(string $modelClass, string $relation, string $expectedForeignKey): void
    {
        $model = new $modelClass;

        $this->assertTrue(
            method_exists($model, $relation),
            "Model {$modelClass} tidak punya relasi {$relation}.",
        );

        $this->assertInstanceOf(Relation::class, $model->{$relation}());
        $this->assertSame($expectedForeignKey, $model->{$relation}()->getForeignKeyName());
    }

    public function test_relations_can_load_the_related_records(): void
    {
        $employer = User::factory()->create();
        $worker = User::factory()->create();
        $city = City::factory()->create();
        $parentCategory = Category::factory()->create();
        $childCategory = Category::factory()->child($parentCategory->id)->create();

        $employerProfile = EmployerProfile::factory()->create([
            'user_id' => $employer->id,
            'city_id' => $city->id,
        ]);
        $workerProfile = WorkerProfile::factory()->create([
            'user_id' => $worker->id,
            'city_id' => $city->id,
        ]);

        $job = JobPost::factory()->create([
            'employer_id' => $employer->id,
            'category_id' => $childCategory->id,
            'city_id' => $city->id,
        ]);

        $application = JobApplication::factory()->create([
            'job_id' => $job->id,
            'worker_id' => $worker->id,
        ]);

        $order = Order::factory()->create([
            'job_id' => $job->id,
            'application_id' => $application->id,
            'worker_id' => $worker->id,
            'employer_id' => $employer->id,
        ]);

        $submission = OrderSubmission::factory()->create([
            'order_id' => $order->id,
            'worker_id' => $worker->id,
        ]);

        $history = OrderStatusHistory::factory()->create([
            'order_id' => $order->id,
            'actor_id' => $employer->id,
        ]);

        $notification = Notification::factory()->create(['user_id' => $worker->id]);

        $this->assertTrue($employer->employerProfile->is($employerProfile));
        $this->assertTrue($worker->workerProfile->is($workerProfile));
        $this->assertTrue($employer->jobPosts->contains($job));
        $this->assertTrue($worker->applications->contains($application));
        $this->assertTrue($worker->ordersAsWorker->contains($order));
        $this->assertTrue($employer->ordersAsEmployer->contains($order));
        $this->assertTrue($worker->notifications->contains($notification));

        $this->assertTrue($job->employer->is($employer));
        $this->assertTrue($job->category->is($childCategory));
        $this->assertTrue($job->city->is($city));
        $this->assertTrue($job->applications->contains($application));
        $this->assertTrue($job->orders->contains($order));

        $this->assertTrue($childCategory->parent->is($parentCategory));
        $this->assertTrue($parentCategory->children->contains($childCategory));
        $this->assertTrue($childCategory->jobPosts->contains($job));

        $this->assertTrue($city->jobPosts->contains($job));
        $this->assertTrue($city->workerProfiles->contains($workerProfile));
        $this->assertTrue($city->employerProfiles->contains($employerProfile));

        $this->assertTrue($application->job->is($job));
        $this->assertTrue($application->worker->is($worker));
        $this->assertTrue($application->order->is($order));

        $this->assertTrue($order->job->is($job));
        $this->assertTrue($order->application->is($application));
        $this->assertTrue($order->worker->is($worker));
        $this->assertTrue($order->employer->is($employer));
        $this->assertTrue($order->submissions->contains($submission));
        $this->assertTrue($order->statusHistories->contains($history));

        $this->assertTrue($submission->order->is($order));
        $this->assertTrue($submission->worker->is($worker));
        $this->assertTrue($history->order->is($order));
        $this->assertTrue($history->actor->is($employer));
        $this->assertTrue($notification->user->is($worker));
    }
}
