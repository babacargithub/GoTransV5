<?php

namespace Tests\Feature\BackOffice;

use App\Enums\PermissionName;
use App\Livewire\BackOffice\UserAccessManagement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionCatalogueSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class UserAccessManagementPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionCatalogueSeeder::class);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.users.index'))->assertRedirect(route('login'));
    }

    public function test_the_users_tab_shows_active_users_only_until_tous_is_pressed(): void
    {
        $activeUser = User::factory()->create(['name' => 'Actif Diallo', 'active' => true]);
        $inactiveUser = User::factory()->create(['name' => 'Inactif Sow', 'active' => false]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->assertSee($activeUser->name)
            ->assertDontSee($inactiveUser->name)
            ->call('showAllUsers')
            ->assertSet('showInactiveUsers', true)
            ->assertSee($inactiveUser->name)
            ->call('showActiveUsersOnly')
            ->assertDontSee($inactiveUser->name);
    }

    public function test_creating_a_user_stores_credentials_and_direct_permissions(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openCreateUser')
            ->set('newUserName', 'Awa Diallo')
            ->set('newUserUsername', 'Awa.Diallo')
            ->set('newUserPassword', 'secret-password')
            ->set('newUserPermissionNames', [PermissionName::CancelPaidBooking->value])
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertSet('showCreateUserModal', false);

        $createdUser = User::where('username', 'awa.diallo')->firstOrFail();
        $this->assertSame('Awa Diallo', $createdUser->name);
        $this->assertTrue((bool) $createdUser->active);
        $this->assertTrue(Hash::check('secret-password', $createdUser->password));
        $this->assertTrue($createdUser->hasDirectPermission(PermissionName::CancelPaidBooking->value));
    }

    public function test_editing_a_user_updates_name_and_email_but_never_the_username(): void
    {
        $user = User::factory()->create(['name' => 'Ancien Nom', 'username' => 'ancien.identifiant']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openEditUser', $user->id)
            ->set('editedUserName', 'Nouveau Nom')
            ->set('editedUserEmail', 'Nouveau.Nom@example.com')
            ->set('editedUserUsername', 'pirate')
            ->call('saveUser')
            ->assertHasNoErrors()
            ->assertSet('showEditUserModal', false);

        $user->refresh();
        $this->assertSame('Nouveau Nom', $user->name);
        $this->assertSame('nouveau.nom@example.com', $user->email);
        $this->assertSame('ancien.identifiant', $user->username);
    }

    public function test_editing_a_user_rejects_an_email_already_taken(): void
    {
        $otherUser = User::factory()->create();
        $user = User::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openEditUser', $user->id)
            ->set('editedUserEmail', $otherUser->email)
            ->call('saveUser')
            ->assertHasErrors(['editedUserEmail']);

        $this->assertNotSame($otherUser->email, $user->fresh()->email);
    }

    public function test_a_user_without_an_email_can_be_renamed_without_providing_one(): void
    {
        $user = User::factory()->create(['email' => 'sans.email.test@users.invalid']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openEditUser', $user->id)
            ->assertSet('editedUserEmail', '')
            ->set('editedUserName', 'Renommé')
            ->call('saveUser')
            ->assertHasNoErrors();

        $this->assertSame('Renommé', $user->fresh()->name);
        $this->assertSame('sans.email.test@users.invalid', $user->fresh()->email);
    }

    public function test_changing_a_password_stores_the_new_hashed_password(): void
    {
        $user = User::factory()->create(['password' => 'old-password-1']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openChangePassword', $user->id)
            ->assertSet('showChangePasswordModal', true)
            ->set('newPassword', 'brand-new-pass')
            ->set('newPasswordConfirmation', 'brand-new-pass')
            ->call('changePassword')
            ->assertHasNoErrors()
            ->assertSet('showChangePasswordModal', false)
            ->assertSet('newPassword', '');

        $user->refresh();
        $this->assertTrue(Hash::check('brand-new-pass', $user->password));
        $this->assertFalse(Hash::check('old-password-1', $user->password));
    }

    public function test_changing_a_password_requires_a_matching_confirmation_and_eight_characters(): void
    {
        $user = User::factory()->create(['password' => 'old-password-1']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openChangePassword', $user->id)
            ->set('newPassword', 'brand-new-pass')
            ->set('newPasswordConfirmation', 'different-pass')
            ->call('changePassword')
            ->assertHasErrors(['newPasswordConfirmation'])
            ->set('newPassword', 'short')
            ->set('newPasswordConfirmation', 'short')
            ->call('changePassword')
            ->assertHasErrors(['newPassword']);

        $this->assertTrue(Hash::check('old-password-1', $user->fresh()->password));
    }

    public function test_a_user_without_edit_permission_cannot_change_a_password(): void
    {
        $user = User::factory()->create(['password' => 'old-password-1']);

        Livewire::actingAs($this->createUserWithPermissions([PermissionName::CreateUser->value]))
            ->test(UserAccessManagement::class)
            ->call('openChangePassword', $user->id)
            ->assertSet('showChangePasswordModal', false)
            ->set('newPassword', 'brand-new-pass')
            ->set('newPasswordConfirmation', 'brand-new-pass')
            ->call('changePassword');

        $this->assertTrue(Hash::check('old-password-1', $user->fresh()->password));
    }

    public function test_a_user_without_edit_permission_cannot_edit_a_user(): void
    {
        $user = User::factory()->create(['name' => 'Intouchable']);

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(UserAccessManagement::class)
            ->call('openEditUser', $user->id)
            ->assertSet('showEditUserModal', false)
            ->assertSet('editingUserId', null);
    }

    public function test_creating_a_user_requires_a_unique_username_and_a_password(): void
    {
        $existingUser = User::factory()->create(['username' => 'taken']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->set('newUserName', 'Autre')
            ->set('newUserUsername', $existingUser->username)
            ->set('newUserPassword', '')
            ->call('createUser')
            ->assertHasErrors(['newUserUsername', 'newUserPassword']);
    }

    public function test_creating_a_user_is_refused_without_the_create_user_permission(): void
    {
        Livewire::actingAs($this->createUserWithPermissions([PermissionName::EditUser->value]))
            ->test(UserAccessManagement::class)
            ->set('newUserName', 'Awa Diallo')
            ->set('newUserUsername', 'awa.refused')
            ->set('newUserPassword', 'secret-password')
            ->call('createUser');

        $this->assertDatabaseMissing('users', ['username' => 'awa.refused']);
    }

    public function test_a_user_with_only_the_create_user_permission_cannot_edit_permissions(): void
    {
        $targetUser = User::factory()->create();

        Livewire::actingAs($this->createUserWithPermissions([PermissionName::CreateUser->value]))
            ->test(UserAccessManagement::class)
            ->call('openUserPermissions', $targetUser->id)
            ->assertSet('showUserPermissionsModal', false)
            ->set('managedUserId', $targetUser->id)
            ->set('selectedPermissionNames', [PermissionName::RefundTicket->value])
            ->call('saveUserPermissions');

        $this->assertFalse($targetUser->fresh()->hasDirectPermission(PermissionName::RefundTicket->value));
    }

    public function test_granting_direct_permissions_to_a_user_persists(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openUserPermissions', $user->id)
            ->assertSet('showUserPermissionsModal', true)
            ->set('selectedPermissionNames', [PermissionName::CancelPaidBooking->value, PermissionName::RefundTicket->value])
            ->call('saveUserPermissions')
            ->assertSet('showUserPermissionsModal', false);

        $user->unsetRelation('permissions');
        $this->assertTrue($user->hasDirectPermission(PermissionName::CancelPaidBooking->value));
        $this->assertTrue($user->hasDirectPermission(PermissionName::RefundTicket->value));
    }

    public function test_assigning_a_role_to_a_user_persists(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'agent-guichet', 'label' => 'Agent guichet', 'guard_name' => 'web']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openUserRoles', $user->id)
            ->set('selectedRoleNames', [$role->name])
            ->call('saveUserRoles');

        $this->assertTrue($user->fresh()->hasRole('agent-guichet'));
    }

    public function test_editing_a_permission_changes_only_its_label(): void
    {
        $permission = Permission::where('name', PermissionName::CancelPaidBooking->value)->firstOrFail();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openEditPermission', $permission->id)
            ->set('permissionLabel', 'Annuler un billet réglé')
            ->call('savePermission')
            ->assertHasNoErrors();

        $fresh = $permission->fresh();
        $this->assertSame('Annuler un billet réglé', $fresh->label);
        $this->assertSame(PermissionName::CancelPaidBooking->value, $fresh->name);
    }

    public function test_creating_a_permission_requires_a_kebab_case_name(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openCreatePermission')
            ->set('permissionName', 'Not Kebab')
            ->set('permissionLabel', 'Test')
            ->call('savePermission')
            ->assertHasErrors(['permissionName']);
    }

    public function test_creating_and_deleting_a_permission(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openCreatePermission')
            ->set('permissionName', 'view-reports')
            ->set('permissionLabel', 'Consulter les rapports')
            ->call('savePermission')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('permissions', ['name' => 'view-reports', 'label' => 'Consulter les rapports']);

        $created = Permission::where('name', 'view-reports')->firstOrFail();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('askToDeletePermission', $created->id)
            ->assertSet('showDeletePermissionModal', true)
            ->call('confirmDeletePermission');

        $this->assertDatabaseMissing('permissions', ['id' => $created->id]);
    }

    public function test_giving_permissions_to_a_role_persists(): void
    {
        $role = Role::create(['name' => 'superviseur', 'label' => 'Superviseur', 'guard_name' => 'web']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openRolePermissions', $role->id)
            ->set('selectedRolePermissionNames', [PermissionName::FreezeDepart->value, PermissionName::UnfreezeDepart->value])
            ->call('saveRolePermissions');

        $this->assertTrue($role->fresh()->hasPermissionTo(PermissionName::FreezeDepart->value));
        $this->assertTrue($role->fresh()->hasPermissionTo(PermissionName::UnfreezeDepart->value));
    }

    public function test_creating_and_deleting_a_role(): void
    {
        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(UserAccessManagement::class)
            ->call('openCreateRole')
            ->set('roleName', 'chef-de-gare')
            ->set('roleLabel', 'Chef de gare')
            ->call('saveRole')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('roles', ['name' => 'chef-de-gare', 'label' => 'Chef de gare']);

        $created = Role::where('name', 'chef-de-gare')->firstOrFail();

        $component->call('askToDeleteRole', $created->id)
            ->call('confirmDeleteRole');

        $this->assertDatabaseMissing('roles', ['id' => $created->id]);
    }

    public function test_a_full_access_user_passes_every_ability_check(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->givePermissionTo(PermissionName::FullAccess->value);

        $this->assertTrue($superAdmin->hasFullAccess());
        $this->assertTrue($superAdmin->can('cancel-paid-booking'));
        $this->assertTrue($superAdmin->can('anything-not-even-defined'));

        $plainUser = User::factory()->create();
        $this->assertFalse($plainUser->can('cancel-paid-booking'));
    }
}
