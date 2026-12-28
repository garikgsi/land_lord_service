<script setup lang="ts">
import type { NotificationDeliveryWindow } from '../../types/models/NotificationDeliveryWindow';

const schedule = defineModel<NotificationDeliveryWindow>({ required: true });

defineProps<{
  days: { value: number; short: string; label: string }[];
  weekdayError: string;
  timeError: string;
  endErrorId: string;
}>();
const emit = defineEmits<{ toggleWeekday: [day: number]; clearTimeError: [] }>();
</script>

<template>
  <div class="d-flex flex-column gap-3">
    <fieldset>
      <legend class="form-label mb-2">
        Дни недели
      </legend>
      <div class="d-flex flex-wrap gap-1">
        <button
          v-for="day in days"
          :key="day.value"
          type="button"
          class="btn schedule-weekday"
          :class="{
            'btn-secondary': schedule.weekdays.includes(day.value),
            'btn-outline-secondary': !schedule.weekdays.includes(day.value),
          }"
          :aria-label="day.label"
          :aria-pressed="schedule.weekdays.includes(day.value)"
          @click="emit('toggleWeekday', day.value)"
        >
          {{ day.short }}
        </button>
      </div>
      <div
        v-if="weekdayError"
        class="invalid-feedback d-block"
        role="alert"
      >
        {{ weekdayError }}
      </div>
    </fieldset>
    <label class="form-check form-switch mb-0">
      <input
        v-model="schedule.excludeHolidays"
        class="form-check-input"
        type="checkbox"
        role="switch"
      />
      <span class="form-check-label">
        Исключать официальные праздники
      </span>
    </label>
    <div class="notification-time-range">
      <label class="notification-time-field">
        <span>
          С
        </span>
        <input
          v-model="schedule.start"
          class="form-control"
          type="time"
          required
          @input="emit('clearTimeError')"
        />
      </label>
      <label class="notification-time-field">
        <span>
          По
        </span>
        <input
          v-model="schedule.end"
          class="form-control"
          :class="{ 'is-invalid': timeError }"
          :aria-invalid="Boolean(timeError)"
          :aria-describedby="endErrorId"
          type="time"
          required
          @input="emit('clearTimeError')"
        />
      </label>
    </div>
    <div
      v-show="timeError"
      :id="endErrorId"
      class="invalid-feedback"
      :class="{ 'd-block': timeError }"
    >
      {{ timeError }}
    </div>
  </div>
</template>

<style scoped>
.schedule-weekday.btn-secondary {
  --tblr-btn-variant-fg: light-dark(var(--tblr-white), var(--tblr-gray-900));
}

.notification-time-range {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: .75rem;
}

.notification-time-field {
  display: flex;
  align-items: center;
  gap: .375rem;
  min-width: 0;
}

.notification-time-field .form-control {
  width: 7rem;
}
</style>
