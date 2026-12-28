<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class NumericRouteIdTest extends TestCase
{
    use RefreshDatabase;

    public static function malformedRoutes(): array
    {
        return [
            ['GET', 'tasks/1dwad'],
            ['PUT', 'tasks/1dwad'],
            ['DELETE', 'tasks/1dwad'],
            ['PATCH', 'tasks/1.5/status'],
            ['POST', 'tasks/-1/assign'],
            ['GET', 'tasks/1x/comments'],
            ['GET', 'tasks/1x/attachments'],
            ['POST', 'tasks/1x/attachments'],
            ['GET', 'projects/1abc'],
            ['PUT', 'projects/1abc'],
            ['DELETE', 'projects/1abc'],
            ['POST', 'projects/1abc/report'],
            ['DELETE', 'comments/1abc'],
            ['GET', 'attachments/1abc/download'],
            ['GET', 'public/attachments/1abc/download'],
        ];
    }

    #[DataProvider('malformedRoutes')]
    public function test_invalid_id_fails_route_matching_before_model_lookup(string $method, string $path): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->app['router']->getRoutes()->match(Request::create('/api/'.$path, $method));
    }

    public function test_malformed_id_cannot_read_update_or_delete_the_numeric_prefix(): void
    {
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Portal']);
        $task = $project->tasks()->create(['title' => 'Original', 'status' => 'todo']);
        $url = '/api/tasks/'.$task->id;

        $this->actingAs($owner)->getJson($url.'dwad')->assertNotFound();
        $this->putJson($url.'dwad', ['title' => 'Changed'])->assertNotFound();
        $this->deleteJson($url.'dwad')->assertNotFound();
        $this->assertDatabaseHas(Task::class, ['id' => $task->id, 'title' => 'Original']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $task->id);
    }
}
