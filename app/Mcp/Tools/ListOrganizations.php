<?php

namespace App\Mcp\Tools;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the organizations you belong to on Swiss Product Seal. Every other tool takes one of their slugs as `organization`.')]
#[IsReadOnly]
class ListOrganizations extends Tool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();

        $organizations = $user->organizations()
            ->orderBy('organizations.name')
            ->get()
            ->map(fn (Organization $organization): array => [
                'slug' => $organization->slug,
                'name' => $organization->name,
                'type' => $organization->type->value,
                'approved' => $organization->isActive(),
            ])
            ->values()
            ->all();

        return Response::structured(['organizations' => $organizations]);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
