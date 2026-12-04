# Role & Access Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Super Admin can manage every role's permissions from a dedicated `/roles` page, with `super_admin` remaining locked and all-powerful.

**Architecture:** Laravel exposes `GET /api/roles` (roles + grouped permission catalog + dependency map) and `PUT /api/roles/{role}` (validated, dependency-normalized Spatie permission sync). React renders a role rail plus a searchable permission matrix, with client-side dependency cascading that matches the server. Only `super_admin` can access the API and the page.

**Tech Stack:** Laravel 12, PHP 8.2, Spatie Laravel Permission 7, React 19, TypeScript 5.7, TanStack Query 5, Tailwind CSS 4, lucide-react.

**Spec:** `docs/superpowers/specs/2026-12-03-role-access-management-design.md`

## Global Constraints

- Only `super_admin` may call `GET /api/roles`, `PUT /api/roles/{role}`, or open `/roles`.
- Role `super_admin` is read-only; its bypass stays untouched.
- A role must keep at least one permission: `permissions` uses `present|array|min:1`.
- No new database migration and no new permission catalog entry.
- `activity_logs.entity_id` stays `null` for role logs; role details go in `meta`.
- Role logs must not appear in the dashboard or report activity feeds.
- `PermissionSeeder` must not overwrite role permissions that already exist.
- All user-facing frontend copy uses `useLanguage().t(id, en)`.
- Follow existing project patterns for controllers, tests, React Query hooks, and Tailwind design tokens.
- Work on a feature branch, not directly on the current branch.

## Review Focus

- **Zero-permission role:** clearing every checkbox must disable Save and the API must reject `permissions: []` with 422; a user must never be left with a role that has no entry point.
- **Dependency cascade:** checking `card.view` must also check `campaign.view` and `board.view`; unchecking `campaign.view` must also uncheck every transitive dependent; server normalization and UI selection must agree exactly.
- **Super Admin lock:** `PUT /api/roles/{super_admin}` must return 403, the UI must disable its checkboxes, and no other role may be able to open `/roles`.
- **Seeder rerun:** customizing `manager` then running `PermissionSeeder` again must preserve the custom set, while `super_admin` must still receive every permission.
- **Activity leak:** a `role`/`permissions_updated` log must not appear in `/api/dashboard/activities` or `/api/reports/users/{user}/activity-logs`, even for viewers with broad activity permissions.

---

## Task 0: Branch and commit the approved docs

**Files:**
- Existing: `docs/superpowers/specs/2026-12-03-role-access-management-design.md`
- Create: `docs/superpowers/plans/2026-12-03-role-access-management.md`

- [ ] **Step 1: Create the feature branch**

```bash
git switch -c feat/role-access-management
```

- [ ] **Step 2: Commit the docs**

```bash
git add docs/superpowers/specs/2026-12-03-role-access-management-design.md docs/superpowers/plans/2026-12-03-role-access-management.md
git commit -m "docs(role): add role access management design and plan"
```

---

## Task 1: Backend role listing endpoint

**Files:**
- Create: `backend/app/Support/RoleCatalog.php`
- Create: `backend/app/Http/Controllers/Api/RoleController.php`
- Modify: `backend/routes/api.php` (inside the authenticated group, near User Management around line 620)
- Test: `backend/tests/Feature/RolePermissionManagementTest.php`

**Interfaces:**
- Consumes: `PermissionCatalog::metadataFor(iterable $permissions): array`, `PermissionCatalog::dependenciesFor(string $permission): array`, `PermissionCatalog::names(): array`, Spatie `Role`, `Permission`.
- Produces:
  - `App\Support\RoleCatalog::for(string $name): array{label: string, description: string}`
  - `RoleController::index(Request $request): JsonResponse`
  - `GET /api/roles` → `data.roles[]`, `data.permission_catalog`, `data.dependencies`, `data.total_permissions`.
  - Role item fields: `id`, `name`, `label`, `description`, `is_super_admin`, `is_locked`, `user_count`, `permission_count`, `permissions`.

- [ ] **Step 1: Write the failing feature test**

Create `backend/tests/Feature/RolePermissionManagementTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolePermissionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_super_admin_can_list_roles_with_permission_catalog(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $response = $this->getJson('/api/roles')->assertOk();

        $response->assertJsonPath('data.roles.0.name', 'super_admin');
        $response->assertJsonStructure([
            'data' => [
                'roles' => [[
                    'id', 'name', 'label', 'description',
                    'is_super_admin', 'is_locked',
                    'user_count', 'permission_count', 'permissions',
                ]],
                'permission_catalog',
                'dependencies',
                'total_permissions',
            ],
        ]);

        $this->assertContains('workspace.update', $response->json('data.roles.0.permissions'));
        $this->assertArrayHasKey('workspace.update', $response->json('data.dependencies'));
    }

    public function test_non_super_admin_cannot_list_roles(): void
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_USER);

        Sanctum::actingAs($user);

        $this->getJson('/api/roles')->assertForbidden();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_SUPER_ADMIN);

        return $user;
    }
}
```

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: FAIL because `/api/roles` does not exist.

- [ ] **Step 3: Implement `RoleCatalog`**

`RoleCatalog::for(string $name)` returns `label` and `description`. Known roles:

| Role | Label | Description |
| --- | --- | --- |
| `super_admin` | Super Admin | Akses penuh, tidak dapat dibatasi. |
| `manager` | Manager | Otoritas penuh satu divisi, termasuk report. |
| `spv` | SPV | Setara Manager untuk operasional divisi. |
| `admin` | Admin | Operasional divisi tanpa hapus data dan master. |
| `koordinator` | Koordinator | Setara Admin untuk operasional divisi. |
| `hrd` | HRD | Baca lintas divisi. |
| `user` | User | Pekerjaan sendiri dan campaign yang diikuti. |

Unknown roles use `Str::headline($name)` and an empty description.

- [ ] **Step 4: Implement `RoleController@index` and the route**

Controller behavior:

- `abort_unless($request->user()?->isSuperAdmin(), 403, 'Hanya Super Admin yang dapat mengelola akses role.')`.
- Query `Permission::where('guard_name','web')->orderBy('name')->pluck('name')`.
- Query roles: `Role::where('guard_name','web')->with('permissions:id,name')->withCount('users')->get()`.
- Sort roles by fixed order `super_admin, manager, spv, admin, koordinator, hrd, user`, then name.
- `rolePayload()` fields:
  - `id`, `name`, `label`, `description` from `RoleCatalog::for()`.
  - `is_super_admin` and `is_locked` true only for `super_admin`.
  - `user_count` from `users_count`.
  - `permission_count` from `$role->permissions->count()`.
  - `permissions` sorted names.
- `permission_catalog` = `PermissionCatalog::metadataFor($permissions)`.
- `dependencies` = map of every permission name to `PermissionCatalog::dependenciesFor($name)`.
- `total_permissions` = count of permission names.

Add routes after the User Management permission routes:

```php
Route::get('roles', [RoleController::class, 'index']);
Route::put('roles/{role}', [RoleController::class, 'update']);
```

Add `use App\Http\Controllers\Api\RoleController;` to the route file imports.

- [ ] **Step 5: Run the tests and verify they pass**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: `2 passed`.

- [ ] **Step 6: Commit**

```bash
git add backend/app/Support/RoleCatalog.php backend/app/Http/Controllers/Api/RoleController.php backend/routes/api.php backend/tests/Feature/RolePermissionManagementTest.php
git commit -m "feat(role): add role access listing endpoint"
```

---

## Task 2: Backend role permission update

**Files:**
- Modify: `backend/app/Http/Controllers/Api/RoleController.php`
- Test: `backend/tests/Feature/RolePermissionManagementTest.php`

**Interfaces:**
- Consumes: `RoleController::rolePayload(Role $role): array`, `RoleCatalog::for()`, `PermissionCatalog::dependenciesFor()`.
- Produces:
  - `RoleController::update(Request $request, Role $role): JsonResponse`
  - `PUT /api/roles/{role}` body `{ "permissions": string[] }`
  - Response `{ "message": string, "data": RoleSummary }`.

- [ ] **Step 1: Add failing update tests**

Add these imports:

```php
use App\Models\ActivityLog;
use App\Support\PermissionCatalog;
```

Append before `private function superAdmin()`:

```php
public function test_super_admin_can_update_role_permissions(): void
{
    $role = Role::findByName('manager', 'web');
    Sanctum::actingAs($this->superAdmin());

    $response = $this->putJson("/api/roles/{$role->id}", [
        'permissions' => ['workspace.view', 'workspace.update'],
    ])->assertOk();

    $this->assertTrue($role->fresh()->hasPermissionTo('workspace.update'));
    $this->assertTrue($role->fresh()->hasPermissionTo('workspace.view'));
    $this->assertContains('workspace.update', $response->json('data.permissions'));
}

public function test_role_permissions_include_transitive_dependencies(): void
{
    $role = Role::findByName('manager', 'web');
    Sanctum::actingAs($this->superAdmin());

    $this->putJson("/api/roles/{$role->id}", [
        'permissions' => ['card.view'],
    ])->assertOk();

    $names = $role->fresh()->permissions->pluck('name');

    $this->assertTrue($names->contains('card.view'));
    $this->assertTrue($names->contains('campaign.view'));
    $this->assertTrue($names->contains('board.view'));
}

public function test_super_admin_role_cannot_be_updated(): void
{
    $role = Role::findByName('super_admin', 'web');
    Sanctum::actingAs($this->superAdmin());

    $this->putJson("/api/roles/{$role->id}", [
        'permissions' => ['workspace.view'],
    ])->assertForbidden();
}

public function test_role_must_keep_at_least_one_permission(): void
{
    $role = Role::findByName('manager', 'web');
    Sanctum::actingAs($this->superAdmin());

    $this->putJson("/api/roles/{$role->id}", [
        'permissions' => [],
    ])->assertStatus(422);
}

public function test_unknown_permission_is_rejected(): void
{
    $role = Role::findByName('manager', 'web');
    Sanctum::actingAs($this->superAdmin());

    $this->putJson("/api/roles/{$role->id}", [
        'permissions' => ['does.not.exist'],
    ])->assertStatus(422);
}

public function test_role_update_is_audited_with_null_entity_id(): void
{
    $role = Role::findByName('manager', 'web');
    Sanctum::actingAs($this->superAdmin());

    $this->putJson("/api/roles/{$role->id}", [
        'permissions' => ['workspace.view'],
    ])->assertOk();

    $log = ActivityLog::query()
        ->where('entity_type', 'role')
        ->where('action', 'permissions_updated')
        ->latest()
        ->first();

    $this->assertNotNull($log);
    $this->assertNull($log->entity_id);
    $this->assertSame('manager', $log->meta['role_name']);
    $this->assertContains('workspace.update', $log->meta['removed']);
}
```

- [ ] **Step 2: Run the tests and verify they fail**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: update tests FAIL because `PUT /api/roles/{role}` is not implemented.

- [ ] **Step 3: Implement `RoleController@update`**

Add imports:

```php
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\PermissionRegistrar;
```

Behavior:

1. `authorizeSuperAdmin($request)`.
2. `abort_if($role->name === 'super_admin', 403, 'Role Super Admin tidak dapat diubah.')`.
3. Validate:
   ```php
   'permissions' => ['present', 'array', 'min:1'],
   'permissions.*' => [
       'string', 'distinct',
       Rule::exists('permissions', 'name')->where('guard_name', 'web'),
   ],
   ```
4. Normalize dependencies with a queue/closure:
   - Start with requested names in a Collection.
   - For each name, add `PermissionCatalog::dependenciesFor($name)` when the dependency exists in the DB and is not already selected.
   - Repeat for newly added dependencies (transitive).
   - Return sorted values.
5. Capture `$before = $role->permissions()->pluck('name')->sort()->values()`.
6. `DB::transaction()`:
   - `$role->syncPermissions($normalized->all())`.
   - `ActivityLogService::log($request->user(), 'role', null, 'permissions_updated', "Mengubah akses role {$role->name}", ['role_id' => (string) $role->id, 'role_name' => $role->name, 'added' => $normalized->diff($before)->values()->all(), 'removed' => $before->diff($normalized)->values()->all()])`.
7. `app(PermissionRegistrar::class)->forgetCachedPermissions()`.
8. Reload `permissions:id,name` and `loadCount('users')`.
9. Return `['message' => 'Akses role berhasil diperbarui.', 'data' => $this->rolePayload($role)]`.

- [ ] **Step 4: Run the tests and verify they pass**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: `8 passed`.

- [ ] **Step 5: Commit**

```bash
git add backend/app/Http/Controllers/Api/RoleController.php backend/tests/Feature/RolePermissionManagementTest.php
git commit -m "feat(role): add role permission update endpoint"
```

---

## Task 3: Hide role logs from activity feeds

**Files:**
- Modify: `backend/app/Http/Controllers/DashboardController.php` (`activityData`, around line 783)
- Modify: `backend/app/Http/Controllers/Api/ReportController.php` (`getUserActivityLogs`, around line 288)
- Test: `backend/tests/Feature/RolePermissionManagementTest.php`

- [ ] **Step 1: Write the failing visibility tests**

Append to `RolePermissionManagementTest`:

```php
public function test_role_logs_are_hidden_from_dashboard_activities(): void
{
    $admin = $this->superAdmin();

    ActivityLog::create([
        'user_id' => $admin->id,
        'entity_type' => 'role',
        'entity_id' => null,
        'action' => 'permissions_updated',
        'description' => 'Mengubah akses role Manager',
    ]);

    ActivityLog::create([
        'user_id' => $admin->id,
        'entity_type' => 'campaign',
        'entity_id' => null,
        'action' => 'created',
        'description' => 'Membuat campaign',
    ]);

    Sanctum::actingAs($admin);

    $types = collect(
        $this->getJson('/api/dashboard/activities')->assertOk()->json('activities.data')
    )->pluck('entity_type');

    $this->assertNotContains('role', $types);
    $this->assertContains('campaign', $types);
}

public function test_role_logs_are_hidden_from_report_activity_logs(): void
{
    $admin = $this->superAdmin();
    $target = User::factory()->create();

    ActivityLog::create([
        'user_id' => $target->id,
        'entity_type' => 'role',
        'entity_id' => null,
        'action' => 'permissions_updated',
        'description' => 'Mengubah akses role Manager',
    ]);

    ActivityLog::create([
        'user_id' => $target->id,
        'entity_type' => 'campaign',
        'entity_id' => null,
        'action' => 'created',
        'description' => 'Membuat campaign',
    ]);

    Sanctum::actingAs($admin);

    $types = collect(
        $this->getJson("/api/reports/users/{$target->id}/activity-logs")
            ->assertOk()
            ->json('data')
    )->pluck('entity_type');

    $this->assertNotContains('role', $types);
    $this->assertContains('campaign', $types);
}
```

- [ ] **Step 2: Run the tests and verify they fail**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: visibility tests FAIL because `role` is still present.

- [ ] **Step 3: Filter the queries**

In `DashboardController::activityData()`, after `$query = ActivityLog::with('user')->latest();`, add:

```php
$query->where('entity_type', '!=', 'role');
```

In `ReportController::getUserActivityLogs()`, add `->where('entity_type', '!=', 'role')` to the `ActivityLog::query()` chain before `->select(...)`.

- [ ] **Step 4: Run the tests and verify they pass**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: `10 passed`.

- [ ] **Step 5: Commit**

```bash
git add backend/app/Http/Controllers/DashboardController.php backend/app/Http/Controllers/Api/ReportController.php backend/tests/Feature/RolePermissionManagementTest.php
git commit -m "fix(activity): hide role permission logs from feeds"
```

---

## Task 4: Make PermissionSeeder non-destructive

**Files:**
- Modify: `backend/database/seeders/PermissionSeeder.php`
- Test: `backend/tests/Feature/RolePermissionManagementTest.php`

- [ ] **Step 1: Write the failing seeder test**

Append to `RolePermissionManagementTest`:

```php
public function test_seeder_preserves_customized_role_permissions(): void
{
    $manager = Role::findByName('manager', 'web');
    $manager->syncPermissions(['workspace.view']);

    $this->seed(PermissionSeeder::class);

    $names = $manager->fresh()->permissions->pluck('name')->all();

    $this->assertSame(['workspace.view'], $names);

    $superAdmin = Role::findByName('super_admin', 'web');
    $allPermissions = Permission::where('guard_name', 'web')->pluck('name')->all();
    $this->assertTrue($superAdmin->hasAllPermissions($allPermissions));
}
```

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: FAIL because the seeder restores manager defaults.

- [ ] **Step 3: Update `PermissionSeeder`**

Replace the final sync block with a single `$roleDefaults` loop:

```php
$roleDefaults = [
    'super_admin' => Permission::where('guard_name', 'web')->pluck('name')->all(),
    'admin' => PermissionCatalog::adminPermissions(),
    'manager' => PermissionCatalog::managerPermissions(),
    'spv' => PermissionCatalog::spvPermissions(),
    'koordinator' => PermissionCatalog::coordinatorPermissions(),
    'hrd' => PermissionCatalog::hrdPermissions(),
    'user' => PermissionCatalog::userPermissions(),
];

foreach ($roleDefaults as $roleName => $permissions) {
    $role = Role::firstOrCreate([
        'name' => $roleName,
        'guard_name' => 'web',
    ]);

    if (
        $roleName === 'super_admin'
        || $role->wasRecentlyCreated
        || $role->permissions()->count() === 0
    ) {
        $role->syncPermissions($permissions);
    }
}
```

Remove the earlier per-role `firstOrCreate` blocks that are now unused; the loop creates every role.

- [ ] **Step 4: Run the test and verify it passes**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: `11 passed`.

- [ ] **Step 5: Commit**

```bash
git add backend/database/seeders/PermissionSeeder.php backend/tests/Feature/RolePermissionManagementTest.php
git commit -m "fix(permission): preserve customized role permissions on seed"
```

---

## Task 5: Frontend role data layer, page shell, and route

**Files:**
- Create: `frontend/src/features/role/types.ts`
- Create: `frontend/src/features/role/api/role.api.ts`
- Create: `frontend/src/features/role/hooks/useRoles.ts`
- Create: `frontend/src/features/role/components/RoleList.tsx`
- Create: `frontend/src/features/role/pages/RoleAccessPage.tsx`
- Modify: `frontend/src/App.tsx`
- Test: TypeScript build and ESLint

**Interfaces:**
- Consumes: `PermissionCatalogModule` from `@/features/user/types`, `api` from `@/lib/axios`, `PageHeader`, `Skeleton`, `useLanguage`.
- Produces:
  - `RoleSummary`, `RoleAccessData`.
  - `getRoleAccess(): Promise<RoleAccessData>`
  - `updateRolePermissions(roleId: number, permissions: string[]): Promise<RoleSummary>`
  - `useRoleAccess()` and `useUpdateRolePermissions()`.
  - `<RoleList roles selectedId onSelect />`.
  - `/roles` route rendering the role rail and a placeholder panel.

- [ ] **Step 1: Create types**

`frontend/src/features/role/types.ts`:

```ts
import type { PermissionCatalogModule } from "@/features/user/types";

export interface RoleSummary {
  id: number;
  name: string;
  label: string;
  description: string;
  is_super_admin: boolean;
  is_locked: boolean;
  user_count: number;
  permission_count: number;
  permissions: string[];
}

export interface RoleAccessData {
  roles: RoleSummary[];
  permission_catalog: PermissionCatalogModule[];
  dependencies: Record<string, string[]>;
  total_permissions: number;
}
```

- [ ] **Step 2: Create API and hooks**

`role.api.ts`:

```ts
import api from "@/lib/axios";
import type { RoleAccessData, RoleSummary } from "../types";

export const getRoleAccess = async (): Promise<RoleAccessData> => {
  const res = await api.get("/roles");
  return res.data.data;
};

export const updateRolePermissions = async (
  roleId: number,
  permissions: string[],
): Promise<RoleSummary> => {
  const res = await api.put(`/roles/${roleId}`, { permissions });
  return res.data.data;
};
```

`useRoles.ts`:

```ts
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import * as api from "../api/role.api";

export const roleAccessKey = ["roles", "access"] as const;

export const useRoleAccess = () =>
  useQuery({
    queryKey: roleAccessKey,
    queryFn: api.getRoleAccess,
    staleTime: 30_000,
    refetchOnWindowFocus: false,
  });

export const useUpdateRolePermissions = () => {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({
      roleId,
      permissions,
    }: {
      roleId: number;
      permissions: string[];
    }) => api.updateRolePermissions(roleId, permissions),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: roleAccessKey });
    },
  });
};
```

- [ ] **Step 3: Create `RoleList`**

Props: `roles: RoleSummary[]`, `selectedId: number | null`, `onSelect: (role: RoleSummary) => void`.

Render a `<nav aria-label="Daftar role">` with one button per role:

- Horizontal scroll on mobile, vertical stack on `lg`.
- Active button uses `border-accent/40 bg-accent-soft text-fg`; inactive uses `border-line bg-surface text-fg-muted`.
- Show `role.label`, a `Lock` icon when `role.is_locked`, and `"{users} user · {permissions} akses"` via `t()`.
- Use `aria-current={active ? "true" : undefined}` and `focus-visible:ring-2 focus-visible:ring-accent/40`.

- [ ] **Step 4: Create the page shell**

`RoleAccessPage`:

- `useRoleAccess()`; local `selectedRoleId`.
- Derive `selectedRole`.
- Effect: if no valid selected id, pick the first non-locked role, else the first role.
- Loading: skeleton header + two-column skeleton.
- Error: message + retry button calling `refetch`.
- Success:
  - `PageHeader` eyebrow "User management", title "Role & akses", description.
  - Grid `lg:grid-cols-[260px_minmax(0,1fr)]`.
  - `RoleList` on the left; `onSelect` sets the id (dirty confirmation comes in Task 6).
  - Right section shows role label, description, and a temporary line: "Matrix permission akan ditambahkan pada task berikutnya."

- [ ] **Step 5: Register the route**

In `frontend/src/App.tsx`:

```tsx
import RoleRoute from "./components/auth/RoleRoute";
const RoleAccessPage = lazy(() => import("@/features/role/pages/RoleAccessPage"));
```

Inside the protected layout, near the User Management route:

```tsx
<Route
  path="/roles"
  element={
    <RoleRoute role="super_admin">
      <RoleAccessPage />
    </RoleRoute>
  }
/>
```

- [ ] **Step 6: Type-check and lint**

```bash
cd frontend
node node_modules/typescript/bin/tsc -b
node node_modules/eslint/bin/eslint.js src/features/role src/App.tsx
```

Expected: both exit 0 with no output.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/features/role frontend/src/App.tsx
git commit -m "feat(role): add role access page shell and data layer"
```

---

## Task 6: Permission matrix, dependency cascade, and save flow

**Files:**
- Create: `frontend/src/features/role/components/PermissionMatrix.tsx`
- Modify: `frontend/src/features/role/pages/RoleAccessPage.tsx`
- Test: TypeScript build, ESLint, manual browser verification

**Interfaces:**
- Consumes: `RoleAccessData`, `RoleSummary`, `PermissionCatalogModule`, `useUpdateRolePermissions()`, `toast`, `confirmDialog`.
- Produces: a searchable matrix and a save flow that sends the exact selected permission names.

- [ ] **Step 1: Create `PermissionMatrix`**

Props:

```ts
type Props = {
  modules: PermissionCatalogModule[];
  selected: Set<string>;
  readOnly: boolean;
  onToggle: (name: string, checked: boolean) => void;
  onToggleModule: (module: PermissionCatalogModule, checked: boolean) => void;
};
```

Behavior:

- Local search state; filter modules by module `key/label/description` or permission `name/label`. If the module matches, show all its permissions.
- Search input with a clear button, using the same styling as `WorkspacePage` search.
- Empty search result message.
- One card per module:
  - Header: module checkbox, label, description, `selectedCount/total`.
  - Module checkbox is checked when all visible permissions are selected, indeterminate when some are selected. Set `indeterminate` via a ref in a small `ModuleCheckbox` component.
  - Permission rows: checkbox + label + monospace permission name.
  - All checkboxes disabled when `readOnly`.
- Module checkbox calls `onToggleModule(module, checked)` with the filtered module object (so search narrows the bulk action).

- [ ] **Step 2: Wire page state and save flow**

Add to `RoleAccessPage`:

- `const updateRole = useUpdateRolePermissions();`
- `selected: Set<string>`, `baseline: Set<string>`.
- Effect on `selectedRole` with dependency `[selectedRole]`: set both sets from `selectedRole.permissions`. `useRoleAccess` sets `refetchOnWindowFocus: false`, so a background refetch does not wipe unsaved edits.
- `readOnly = selectedRole?.is_locked ?? false`.
- `isDirty` = sizes differ or any selected permission is missing from baseline.
- `changeCount` = symmetric difference size.
- `addWithDependencies(next, name)`:
  - Add `name`.
  - Recursively add every name in `data.dependencies[name]`, using a `seen` set to avoid cycles.
- `removeWithDependents(next, name)`:
  - Delete `name`.
  - Recursively delete every permission whose `data.dependencies[permission]` includes `name`, using a `seen` set.
- `togglePermission(name, checked)`:
  - Ignore when readOnly.
  - Clone selected; add with dependencies when checked, remove with dependents when unchecked; set state.
- `toggleModule(module, checked)`:
  - Ignore when readOnly.
  - Clone selected; for each permission in `module.permissions`, add or remove with the same cascade; set state.
- `selectAll`: add every permission in `data.permission_catalog` with dependencies.
- `clearAll`: set an empty set.
- `handleSelectRole(role)`:
  - If dirty, `confirmDialog({ variant: "danger", ... })`; return when cancelled.
  - Set the new role id.
- `save()`:
  - Guard: selected role exists, not readOnly, dirty, and `selected.size > 0`.
  - `await updateRole.mutateAsync({ roleId: selectedRole.id, permissions: [...selected].sort() })`.
  - On success: `setBaseline(new Set(selected))`, success toast.
  - On error: error toast.

- [ ] **Step 3: Replace the placeholder panel**

Panel contents:

- Header: role label, description, "Terkunci" badge for `super_admin`.
- "Pilih semua" and "Kosongkan" buttons for editable roles.
- Super Admin note when locked: "Super Admin selalu memiliki seluruh akses..."
- `<PermissionMatrix modules={data.permission_catalog} selected={selected} readOnly={readOnly} onToggle={togglePermission} onToggleModule={toggleModule} />`.
- Editable footer (sticky):
  - If `selected.size === 0`: warning "Role harus memiliki minimal satu permission."
  - Else if `changeCount > 0`: "{count} perubahan"; else "Tidak ada perubahan".
  - Note: "Perubahan berlaku setelah pengguna memuat ulang halaman."
  - Reset button sets `selected` to `baseline`, disabled when not dirty.
  - Save button disabled when not dirty, zero selected, or mutation pending; label "Menyimpan..." while pending.
- Locked role: no footer and no save button.

- [ ] **Step 4: Type-check and lint**

```bash
cd frontend
node node_modules/typescript/bin/tsc -b
node node_modules/eslint/bin/eslint.js src/features/role
```

Expected: both exit 0 with no output. Fix unused imports and hook dependency warnings.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/features/role
git commit -m "feat(role): add permission matrix and save flow"
```

---

## Task 7: Navigation and User Management link

**Files:**
- Modify: `frontend/src/layout/AppSidebar.tsx`
- Modify: `frontend/src/pages/UserProfiles.tsx`
- Test: TypeScript build, ESLint, manual navigation

- [ ] **Step 1: Add the sidebar item**

- Add `ShieldCheck` to the `lucide-react` import in `AppSidebar.tsx`.
- Add to `navEnglish`: `"Role & akses": "Roles & access"`.
- In `navItems`, directly after the User Management item, add:
  ```tsx
  ...(isSuperAdmin
    ? [{ icon: <ShieldCheck />, name: "Role & akses", path: "/roles" }]
    : []),
  ```
- Add `isSuperAdmin` to the `navItems` `useMemo` dependency array.

- [ ] **Step 2: Add the User Management header button**

In `UserProfiles.tsx`, before the Sign out `Button`, add:

```tsx
<Button
  variant="outline"
  size="sm"
  startIcon={<Shield />}
  onClick={() => navigate("/roles")}
>
  {t("Role & akses", "Roles & access")}
</Button>
```

`Shield` and `navigate` are already imported.

- [ ] **Step 3: Type-check and lint**

```bash
cd frontend
node node_modules/typescript/bin/tsc -b
node node_modules/eslint/bin/eslint.js src/layout/AppSidebar.tsx src/pages/UserProfiles.tsx
```

Expected: both exit 0 with no output.

- [ ] **Step 4: Commit**

```bash
git add frontend/src/layout/AppSidebar.tsx frontend/src/pages/UserProfiles.tsx
git commit -m "feat(role): add role access navigation"
```

---

## Task 8: End-to-end verification

**Files:**
- No new files unless verification finds a bug.

- [ ] **Step 1: Run the backend role tests**

```bash
cd backend
php artisan test --filter=RolePermissionManagementTest
```

Expected: all tests pass.

- [ ] **Step 2: Run the broader permission/workspace regression tests**

```bash
cd backend
php artisan test --filter="Permission|Workspace"
```

Expected: all tests pass. If a pre-existing test fails for an unrelated reason, verify it also fails on the base commit before changing code.

- [ ] **Step 3: Run the frontend type-check and lint**

```bash
cd frontend
node node_modules/typescript/bin/tsc -b
node node_modules/eslint/bin/eslint.js src/features/role src/App.tsx src/layout/AppSidebar.tsx src/pages/UserProfiles.tsx
```

Expected: both exit 0 with no output.

- [ ] **Step 4: Manual Super Admin check**

Use a Super Admin account in the local app:

1. Open `/roles`; `super_admin` is listed first, locked, all checked and disabled.
2. Select `manager`; permission count matches the API.
3. Check `workspace.update`; `workspace.view` becomes checked automatically.
4. Uncheck `campaign.view`; `card.view`, `board.view`, and dependents become unchecked.
5. Check `card.view`; `campaign.view` and `board.view` become checked.
6. Save, refresh, and verify the set persists.
7. Clear all; Save is disabled and the warning appears.
8. Restore the original `manager` permissions and save.

- [ ] **Step 5: Manual non-Super Admin check**

Log in as a non-Super Admin user:

1. Open `/roles` directly; the app redirects away.
2. Call `GET /api/roles` directly; the API returns 403.
3. The sidebar does not show "Role & akses".
4. User Management remains inaccessible as before.

- [ ] **Step 6: Commit verification fixes**

If verification required changes:

```bash
git add <changed-files>
git commit -m "fix(role): address role access verification findings"
```

If no changes were needed, skip this step.

---

## Self-Review Notes

- **Spec coverage:** API listing (Task 1), update/dependencies/audit (Task 2), activity visibility (Task 3), seeder (Task 4), data layer and route (Task 5), matrix/cascade/save (Task 6), navigation (Task 7), verification (Task 8).
- **Zero-permission rule:** backend validation, UI Save disable, and tests.
- **Dependency map:** returned by the API, consumed by the UI, tested on both sides.
- **Super Admin lock:** backend 403, `RoleRoute`, disabled matrix, manual check.
- **Seeder:** non-destructive behavior implemented and tested.
- **Activity leak:** filtered and tested.
- **No migration:** no task adds a migration.
