<?php

namespace ErnestDefoe\Depot\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A category's address only changes when the change asks for it: a new
 * description or a new name must not move the category's pages.
 */
class CategoryEditTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-depot');
        $this->prepareDatabase([
            'depot_categories' => [
                ['id' => 1, 'name' => 'Members & groups', 'slug' => 'members', 'position' => 0, 'file_count' => 0],
            ],
        ]);
    }

    private function save(array $body, ?int $id = 1): array
    {
        $response = $this->send($this->request($id ? 'PATCH' : 'POST', '/api/depot/categories'.($id ? "/$id" : ''), ['authenticatedAs' => 1, 'json' => $body]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $row = $this->database()->table('depot_categories')->where('id', $id ?? $this->database()->table('depot_categories')->max('id'))->first(['slug', 'name', 'description']);

        return (array) $row;
    }

    #[Test]
    public function a_description_only_change_keeps_the_address(): void
    {
        $row = $this->save(['description' => 'Groups, badges and profiles.']);

        $this->assertSame('members', $row['slug']);
        $this->assertSame('Groups, badges and profiles.', $row['description']);
    }

    #[Test]
    public function a_rename_keeps_the_address(): void
    {
        $this->assertSame('members', $this->save(['name' => 'Members and groups'])['slug']);
    }

    #[Test]
    public function an_address_that_is_sent_is_used(): void
    {
        $this->assertSame('people', $this->save(['slug' => 'People'])['slug']);
    }

    #[Test]
    public function an_empty_address_is_made_from_the_name_as_the_form_says(): void
    {
        $this->assertSame('members-groups', $this->save(['slug' => '', 'name' => 'Members & groups'])['slug']);
    }

    #[Test]
    public function a_new_category_without_an_address_gets_one_from_its_name(): void
    {
        $this->assertSame('site-tools', $this->save(['name' => 'Site tools'], null)['slug']);
    }
}
