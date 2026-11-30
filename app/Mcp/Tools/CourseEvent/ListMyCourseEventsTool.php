<?php

namespace App\Mcp\Tools\CourseEvent;

use App\Http\Resources\CourseEventResource;
use App\Models\CourseEvent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Listet alle vom authentifizierten Nutzer erstellten Kurs-Events (inkl. Kurs und Stadt), absteigend nach Startdatum. Optional nach Kurs filterbar.')]
class ListMyCourseEventsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::error('Nicht authentifiziert.');
        }

        $events = CourseEvent::query()
            ->with(['course:id,name', 'city:id,name'])
            ->where('created_by', $user->getAuthIdentifier())
            ->when(
                $request->filled('course_id'),
                fn ($query) => $query->where('course_id', $request->integer('course_id'))
            )
            ->orderByDesc('from')
            ->get();

        /*
         * Serialised through CourseEventResource so that listing a course event and then
         * updating it hands an agent ONE key set (issue #146); the raw model used to
         * miss every `*_iso` twin. `nostr_status` is not part of the resource, but the
         * raw list carried it, so it stays here for existing consumers of this tool.
         */
        return Response::json(
            $events->map(fn (CourseEvent $event): array => [
                ...CourseEventResource::make($event)->resolve(),
                'nostr_status' => $event->nostr_status,
            ])->all()
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'course_id' => $schema->integer()->description('Filtert die Kurs-Events auf einen bestimmten Kurs.'),
        ];
    }
}
