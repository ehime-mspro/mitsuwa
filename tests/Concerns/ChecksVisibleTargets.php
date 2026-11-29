<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;
use App\Support\Approval\LaunchState;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 描いた画面のリンク・フォームの送り先を、その画面を見ている人でルートの門に当てる
 * （押せないボタン・リンクを出さない。設計メモ 2026-11-27-button-audit）。
 *
 * 門の判定（role・department.access・決裁の門番・決裁のみの締め出し）は、ミドルウェアと同じ規則を
 * ここに自分で持つ（`User::canAccessDepartment()` を呼ばない＝実装の写しでなく門の写しで見る）。
 *
 * 見ないもの: `<script>` の中の URL（JS が組む送り先）・外部の URL・`password.change` の門
 * （テストの利用者は `must_change_password` が false）・部署が本文で決まる API の `department.access`。
 */
trait ChecksVisibleTargets
{
    /**
     * 画面の HTML にある `<a href>` とフォームの `action`（方式は `method` と `_method`）。
     * ローカルの URL だけを「パス＋クエリ」にして返す（`#` 以降は落とす）。
     *
     * @return list<array{kind: string, method: string, path: string, route: ?string}>
     */
    protected function visibleTargets(string $html): array
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $xp = new \DOMXPath($dom);

        $targets = [];
        foreach ($xp->query('//a[@href]') as $a) {
            $path = $this->visibleLocalPath(trim($a->getAttribute('href')));
            if ($path !== null) {
                $targets[] = $this->visibleTarget('a', 'GET', $path);
            }
        }
        foreach ($xp->query('//form[@action]') as $form) {
            $path = $this->visibleLocalPath(trim($form->getAttribute('action')));
            if ($path === null) {
                continue;
            }
            $method = strtoupper($form->getAttribute('method') ?: 'GET');
            foreach ($xp->query('.//input[@name="_method"]', $form) as $input) {
                $method = strtoupper($input->getAttribute('value'));
            }
            $targets[] = $this->visibleTarget('form', $method, $path);
        }

        return $targets;
    }

    /**
     * ルートの門をその人で判定し、断られる門の名前を返す（通れば空）。
     *
     * @return list<string>
     */
    protected function refusalsFor(Route $route, User $user): array
    {
        $reasons = [];
        foreach ($route->gatherMiddleware() as $mw) {
            if (! is_string($mw)) {
                continue;
            }
            if (str_starts_with($mw, 'role:')) {
                if (! in_array($user->role->value, explode(',', substr($mw, 5)), true)) {
                    $reasons[] = $mw;
                }
            } elseif ($mw === 'department.access' || str_starts_with($mw, 'department.access:')) {
                if ($user->isExecutive()) {
                    continue;
                }
                $codes = str_contains($mw, ':')
                    ? explode(',', explode(':', $mw, 2)[1])
                    : array_filter([$this->visibleRouteParameter($route, 'department')]);
                if ($codes === []) {
                    // 部署が本文で決まる API。ここでは判定しない
                    continue;
                }
                $member = false;
                foreach ($codes as $code) {
                    $member = $member || $user->belongsToDepartment($code);
                }
                if (! $member) {
                    $reasons[] = $mw;
                }
            } elseif ($mw === 'approval.admin') {
                if (! $user->isApprovalAdmin()) {
                    $reasons[] = $mw;
                }
            } elseif ($mw === 'approval.launched') {
                if (! LaunchState::opensFor($user)) {
                    $reasons[] = $mw;
                }
            }
        }

        if ($user->isApprovalOnly()) {
            $name = (string) $route->getName();
            $allowed = str_starts_with($name, 'approvals.')
                || in_array($name, ['password.change', 'password.update', 'logout'], true)
                || in_array('guest', $route->gatherMiddleware(), true);
            if (! $allowed) {
                $reasons[] = 'approval_only';
            }
        }

        return $reasons;
    }

    /** 描いた送り先のどれか 1 つでもその人で断られるなら落とす。 */
    protected function assertEveryTargetOpensFor(string $html, User $user): void
    {
        $this->addToAssertionCount(1);
        $departments = $user->departments()->pluck('code')->sort()->values()->implode(',');
        foreach ($this->visibleTargets($html) as $target) {
            $route = $this->visibleMatch($target['path'], $target['method']);
            if ($route === null) {
                $this->fail(sprintf(
                    '「%s %s」はこのアプリのどのルートにも当たらない（ルートが無いか、方式が合わない）のに出ている',
                    $target['method'],
                    $target['path'],
                ));
            }
            $refusals = $this->refusalsFor($route, $user);
            if ($refusals !== []) {
                $this->fail(sprintf(
                    '「%s %s」（%s）は %s・部署 %s では %s で断られるのに出ている',
                    $target['method'],
                    $target['path'],
                    $target['route'],
                    $user->role->value,
                    $departments === '' ? 'なし' : $departments,
                    implode('・', $refusals),
                ));
            }
        }
    }

    /** `$url` は `route()` の戻り値をそのまま渡す。方式とパス＋クエリの完全一致で比べる。 */
    protected function assertTargetShown(string $html, string $method, string $url): void
    {
        $path = $this->visibleLocalPath($url);
        $this->assertTrue(
            $this->visibleHas($html, $method, $path),
            "「{$method} {$path}」の送り先が出ていない",
        );
    }

    protected function assertTargetNotShown(string $html, string $method, string $url): void
    {
        $path = $this->visibleLocalPath($url);
        $this->assertFalse(
            $this->visibleHas($html, $method, $path),
            "「{$method} {$path}」の送り先が出ている",
        );
    }

    /**
     * 部署の行は `Department::firstOrCreate(['code' => …], ['name' => …])`。
     * `DepartmentSeeder` を流す土台では、先に種を流してから呼ぶ（逆順だと種の `create()` が一意制約で落ちる）。
     */
    protected function userWith(UserRole $role, string ...$departments): User
    {
        $factory = User::factory();
        if ($role === UserRole::ApprovalOnly) {
            $factory = $factory->approvalOnly();
        }
        $user = $factory->create(['role' => $role->value, 'must_change_password' => false]);

        $ids = [];
        foreach ($departments as $code) {
            $ids[] = Department::firstOrCreate(['code' => $code], ['name' => $code])->id;
        }
        $user->departments()->sync($ids);

        return $user->fresh();
    }

    private function visibleHas(string $html, string $method, ?string $path): bool
    {
        foreach ($this->visibleTargets($html) as $target) {
            if ($target['method'] === strtoupper($method) && $target['path'] === $path) {
                return true;
            }
        }

        return false;
    }

    /** @return array{kind: string, method: string, path: string, route: ?string} */
    private function visibleTarget(string $kind, string $method, string $path): array
    {
        $route = $this->visibleMatch($path, $method);

        return ['kind' => $kind, 'method' => $method, 'path' => $path, 'route' => $route === null ? null : ($route->getName() ?? $route->uri())];
    }

    private function visibleMatch(string $path, string $method): ?Route
    {
        try {
            return $this->app['router']->getRoutes()->match(Request::create($path, $method));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return null;
        }
    }

    /** ローカルの URL なら「パス＋クエリ」を返す。ほかは null。 */
    private function visibleLocalPath(string $href): ?string
    {
        if ($href === '' || $href[0] === '#' || preg_match('/^(javascript|mailto|tel|data|blob):/i', $href)) {
            return null;
        }
        if (preg_match('#^https?://([^/]+)(.*)$#i', $href, $m)) {
            if (! preg_match('/^localhost(:\d+)?$/i', $m[1])) {
                return null;
            }
            $href = $m[2] === '' ? '/' : $m[2];
        } elseif ($href[0] !== '/') {
            return null;
        }
        $href = preg_replace('/#.*$/', '', $href);

        return $href === '' ? '/' : $href;
    }

    private function visibleRouteParameter(Route $route, string $name): ?string
    {
        try {
            $value = $route->parameter($name);
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) ? $value : null;
    }
}
