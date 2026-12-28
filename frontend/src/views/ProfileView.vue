<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { IconDots, IconKey, IconMail, IconSettings } from '@tabler/icons-vue';
import ChangePasswordModal from '../components/ChangePasswordModal.vue';
import ProfileBasicInfo from '../components/ProfileBasicInfo.vue';
import UserAvatar from '../components/UserAvatar.vue';
import ActionMenu from '../components/ui/ActionMenu.vue';
import Badge from '../components/ui/Badge.vue';
import NotificationChannelSchedules from '../components/ui/NotificationChannelSchedules.vue';
import { useAuthStore } from '../store/auth';
import { useRolesStore } from '../store/roles';

const auth = useAuthStore();
const router = useRouter();
const roles = useRolesStore();
const passwordModalOpen = ref(false);
const profileName = computed(() => [auth.user?.firstName, auth.user?.lastName].filter(Boolean).join(' '));
const accountActions = [{ value: 'account', label: 'Учётная запись', icon: IconSettings }] as const;

function openAccount() {
  if (!auth.user) return;

  return router.push({ path: '/admin/users/' + auth.user.id, query: { returnTo: '/profile' } });
}
</script>

<template>
  <div
    v-if="auth.user"
    class="profile-page row g-3"
  >
    <header class="col-12 pb-2">
      <div class="row g-3 align-items-center">
        <div class="col-auto">
          <UserAvatar
            class="avatar-lg"
            :url="auth.user.avatarUrl"
            :first-name="auth.user.firstName"
            :last-name="auth.user.lastName"
          />
        </div>
        <div class="col profile-identity">
          <h1 class="fw-bold m-0 text-break">
            {{ profileName || auth.user.email }}
          </h1>
          <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
            <span
              v-if="profileName"
              class="d-inline-flex align-items-center gap-1 text-secondary text-break"
            >
              <IconMail
                :size="16"
                class="flex-shrink-0"
                aria-hidden="true"
              />
              <span>
                {{ auth.user.email }}
              </span>
            </span>
            <Badge
              v-for="role in auth.user.roles"
              :key="role"
              :color="roles.colors[role]"
            >
              {{ roles.labels[role] ?? role }}
            </Badge>
          </div>
        </div>
        <div class="col-12 col-sm-auto ms-sm-auto">
          <div class="btn-list profile-actions">
            <ActionMenu
              v-if="auth.isAdmin"
              label="Действия профиля"
              icon-only
              :items="accountActions"
              @select="openAccount"
            >
              <template #icon>
                <IconDots
                  :size="20"
                  aria-hidden="true"
                />
              </template>
            </ActionMenu>
            <button
              type="button"
              class="btn btn-icon"
              aria-label="Изменить пароль"
              title="Изменить пароль"
              @click="passwordModalOpen = true"
            >
              <IconKey
                :size="20"
                aria-hidden="true"
              />
            </button>
          </div>
        </div>
      </div>
    </header>

    <div class="col-12 col-lg-5 profile-column">
      <ProfileBasicInfo />
    </div>

    <div class="col-12 col-lg-7 profile-column">
      <NotificationChannelSchedules personal />
    </div>
  </div>

  <ChangePasswordModal
    v-if="passwordModalOpen"
    @close="passwordModalOpen = false"
  />
</template>

<style scoped>
.profile-page {
  --profile-font-scale: .9;
}

.profile-page h1 {
  font-size: calc(var(--tblr-font-size-h1) * var(--profile-font-scale));
}

.profile-page :deep(.card-title) {
  font-size: calc(1.25rem * var(--profile-font-scale));
}

.profile-page :deep(.notification-channel-title) {
  font-size: calc(1.125rem * var(--profile-font-scale));
}

@media (min-width: 992px) {
  .profile-page:not(:has(> .profile-column > .card > form)) > .profile-column {
    display: grid;
  }
}

.profile-identity {
  min-width: 0;
}

.profile-actions :deep(.btn-icon) {
  min-block-size: 2.5rem;
  min-inline-size: 2.5rem;
}
</style>
