<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * 部署の判定 User::canAccessDepartment() と、部品 <x-department-link>。
 */
class DepartmentLinkTest extends TestCase
{
    use RefreshDatabase;

    private function userIn(UserRole $role, string ...$codes): User
    {
        $user = User::factory()->create(['role' => $role->value, 'must_change_password' => false]);
        foreach ($codes as $code) {
            $department = Department::firstOrCreate(['code' => $code], ['name' => $code]);
            $user->departments()->attach($department->id);
        }

        return $user;
    }

    private function render(): string
    {
        return Blade::render('<x-department-link department="realestate" href="/x/1" class="c" target="_blank">名前</x-department-link>');
    }

    public function test_executive_can_access_every_department_without_rows(): void
    {
        $user = $this->userIn(UserRole::Executive);

        $this->assertTrue($user->canAccessDepartment('realestate'));
        $this->assertTrue($user->canAccessDepartment());
    }

    public function test_members_can_access_only_their_departments(): void
    {
        $user = $this->userIn(UserRole::Manager, 'housing');

        $this->assertTrue($user->canAccessDepartment('housing'));
        $this->assertFalse($user->canAccessDepartment('realestate'));
        $this->assertTrue($user->canAccessDepartment('realestate', 'housing'));
        $this->assertFalse($user->canAccessDepartment());
    }

    public function test_link_renders_an_anchor_for_members(): void
    {
        $this->actingAs($this->userIn(UserRole::Manager, 'housing', 'realestate'));

        $html = $this->render();

        $this->assertStringContainsString('<a href="/x/1"', $html);
        $this->assertStringContainsString('class="c"', $html);
        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('>名前</a>', $html);
    }

    public function test_link_renders_plain_text_for_outsiders(): void
    {
        $this->actingAs($this->userIn(UserRole::Manager, 'housing'));

        $html = $this->render();

        $this->assertStringContainsString('<span>名前</span>', $html);
        $this->assertStringNotContainsString('href', $html);
        $this->assertStringNotContainsString('class="c"', $html);
        $this->assertStringNotContainsString('target', $html);
    }

    /**
     * 部品は後ろに空白を出さない。並べるリンク（区画の「紐づいているもの」の「、」）の前に空白が入るため。
     */
    public function test_link_has_no_trailing_whitespace(): void
    {
        $this->actingAs($this->userIn(UserRole::Manager, 'housing', 'realestate'));
        $this->assertMatchesRegularExpression('#</a>\z#', $this->render());

        $this->actingAs($this->userIn(UserRole::Manager, 'housing'));
        $this->assertMatchesRegularExpression('#</span>\z#', $this->render());
    }

    public function test_link_accepts_a_comma_list(): void
    {
        $this->actingAs($this->userIn(UserRole::Manager, 'housing'));

        $html = Blade::render('<x-department-link department="housing,realestate" href="/x/1">名前</x-department-link>');

        $this->assertStringContainsString('<a href="/x/1"', $html);
    }
}
