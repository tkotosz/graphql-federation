<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation;

use GraphQL\Language\AST\DirectiveDefinitionNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\TypeDefinitionNode;

/**
 * The definitions of the Federation v2 directives and the types they use, so that a subgraph's
 * SDL can use them without defining them (the usual way to write a subgraph). A definition the
 * SDL already has is left out, so an SDL that defines some of them itself still builds.
 *
 * The directives are known by their standard names; renaming them through `@link(import:)`
 * is not supported.
 */
final class FederationDefinitions
{
    private const string LOCATIONS_ALL = 'FIELD_DEFINITION | OBJECT | INTERFACE | UNION | ARGUMENT_DEFINITION | SCALAR | ENUM | ENUM_VALUE | INPUT_OBJECT | INPUT_FIELD_DEFINITION';

    /** @return array<string, string> name (`@` for directives) => definition */
    private static function definitions(): array
    {
        return [
            '_Any' => 'scalar _Any',
            'FieldSet' => 'scalar FieldSet',
            'link__Import' => 'scalar link__Import',
            'link__Purpose' => 'enum link__Purpose { SECURITY EXECUTION }',
            'federation__Scope' => 'scalar federation__Scope',
            'federation__Policy' => 'scalar federation__Policy',
            'federation__ContextFieldValue' => 'scalar federation__ContextFieldValue',
            '_Service' => 'type _Service { sdl: String! }',
            '@link' => 'directive @link(url: String!, as: String, for: link__Purpose, import: [link__Import]) repeatable on SCHEMA',
            '@key' => 'directive @key(fields: FieldSet!, resolvable: Boolean = true) repeatable on OBJECT | INTERFACE',
            '@requires' => 'directive @requires(fields: FieldSet!) on FIELD_DEFINITION',
            '@provides' => 'directive @provides(fields: FieldSet!) on FIELD_DEFINITION',
            '@external' => 'directive @external on OBJECT | FIELD_DEFINITION',
            '@extends' => 'directive @extends on OBJECT | INTERFACE',
            '@shareable' => 'directive @shareable repeatable on OBJECT | FIELD_DEFINITION',
            '@tag' => 'directive @tag(name: String!) repeatable on ' . self::LOCATIONS_ALL . ' | SCHEMA',
            '@inaccessible' => 'directive @inaccessible on ' . self::LOCATIONS_ALL,
            '@override' => 'directive @override(from: String!, label: String) on FIELD_DEFINITION',
            '@composeDirective' => 'directive @composeDirective(name: String!) repeatable on SCHEMA',
            '@interfaceObject' => 'directive @interfaceObject on OBJECT',
            '@authenticated' => 'directive @authenticated on FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM',
            '@requiresScopes' => 'directive @requiresScopes(scopes: [[federation__Scope!]!]!) on FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM',
            '@policy' => 'directive @policy(policies: [[federation__Policy!]!]!) on FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM',
            '@context' => 'directive @context(name: String!) repeatable on INTERFACE | OBJECT | UNION',
            '@fromContext' => 'directive @fromContext(field: federation__ContextFieldValue) on ARGUMENT_DEFINITION',
            '@cost' => 'directive @cost(weight: Int!) on ARGUMENT_DEFINITION | ENUM | FIELD_DEFINITION | INPUT_FIELD_DEFINITION | OBJECT | SCALAR',
            '@listSize' => 'directive @listSize(assumedSize: Int, slicingArguments: [String!], sizedFields: [String!], requireOneSlicingArgument: Boolean = true) on FIELD_DEFINITION',
        ];
    }

    /** The definitions the document does not have itself, as SDL. */
    public static function missingFrom(DocumentNode $document): string
    {
        $defined = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof DirectiveDefinitionNode) {
                $defined['@' . $definition->name->value] = true;
            } elseif ($definition instanceof TypeDefinitionNode) {
                $defined[$definition->getName()->value] = true;
            }
        }

        return implode("\n", array_diff_key(self::definitions(), $defined));
    }
}
