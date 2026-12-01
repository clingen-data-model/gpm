<script setup>
import { computed, ref, watch } from 'vue';
import ModalDialog from '@/components/ModalDialog.vue';
const props = defineProps({ request: { type: Object, required: true }, busy: Boolean, errors: { type: Object, default: () => ({}) } });
const emit = defineEmits(['review']);
const comment = ref('');
const action = ref(null);
const labels = { request_revision: 'Request Revision', forward: 'Forward to OC Chairs', approve: 'Approve', submitted: 'Submitted', resubmitted: 'Resubmitted', revision_requested: 'Revision Requested', forwarded: 'Forwarded to OC Chairs', approved: 'Approved' };
const confirmOpen = computed({ get: () => !!action.value, set: value => { if (!value) action.value = null; } });
const valid = computed(() => action.value !== 'request_revision' || comment.value.trim().length > 0);
watch(() => props.request.version, () => { action.value = null; comment.value = ''; });
</script>

<template>
  <section class="border rounded p-3 space-y-3" aria-label="Inactivation review">
    <h3>Review history</h3>
    <p v-if="!request.history?.length">No review activity yet.</p>
    <ol v-else class="space-y-3">
      <li v-for="entry in request.history" :key="entry.id" class="border-b pb-2">
        <strong>{{ labels[entry.action] || entry.action }}</strong>
        <span> &middot; {{ entry.reviewer }} &middot; {{ new Date(entry.created_at).toLocaleString() }}</span>
        <p v-if="entry.comment" class="whitespace-pre-wrap">{{ entry.comment }}</p>
      </li>
    </ol>
    <template v-if="request.review_actions?.length">
      <label class="block font-medium" for="inactivation-review-comment">Review comment (required for revisions)</label>
      <textarea id="inactivation-review-comment" v-model="comment" :disabled="busy" maxlength="10000" rows="4" class="w-full border rounded p-2" />
      <p class="text-sm text-gray-600">Decision comments are shared with the Expert Panel.</p>
      <div class="flex flex-wrap gap-2">
        <button v-for="available in request.review_actions" :key="available" type="button" class="btn" :disabled="busy" @click="action = available">{{ labels[available] }}</button>
      </div>
    </template>
    <ModalDialog v-model="confirmOpen" :title="labels[action] || 'Review request'" :hide-close="busy" size="sm">
      <p v-if="action === 'approve'">Approve this request? This is final: the Expert Panel will immediately become inactive, its updated status will be published to DX, and approval notifications will be sent.</p>
      <p v-else-if="action === 'forward'">Send this request to OC Chairs for review?</p>
      <p v-else>Return this request to the Expert Panel for correction? Resubmission will return to the current review stage.</p>
      <p v-if="!valid" role="alert" class="text-red-700">Enter a comment explaining the required revisions before confirming.</p>
      <p v-if="comment" class="whitespace-pre-wrap mt-2">{{ comment }}</p>
      <div v-if="Object.keys(errors).length" role="alert" class="text-red-700">
        <p v-for="(messages, field) in errors" :key="field">{{ messages.join(' ') }}</p>
      </div>
      <div class="flex gap-2 mt-4">
        <button type="button" class="btn" :disabled="busy || !valid" @click="emit('review', { action, comment })">Confirm {{ labels[action] }}</button>
        <button type="button" class="btn" :disabled="busy" @click="action = null">Cancel</button>
      </div>
    </ModalDialog>
  </section>
</template>
