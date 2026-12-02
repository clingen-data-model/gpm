<script setup>
import { computed, ref, watch } from 'vue';
import ModalDialog from '@/components/ModalDialog.vue';
const props = defineProps({ request: { type: Object, required: true }, busy: Boolean, errors: { type: Object, default: () => ({}) } });
const emit = defineEmits(['review', 'judgement']);
const decisionLabels = { approve: 'Approve', 'approve-after-revisions': 'Approve After Revisions', 'request-revisions': 'Request Revisions' };
const ownJudgement = computed(() => props.request.judgements?.find(j => j.is_mine && j.review_round === props.request.review_round));
const decision = ref('approve');
const judgementComment = ref('');
const confirmWithdraw = ref(false);
watch(() => props.request.version, () => {
  decision.value = ownJudgement.value?.decision || 'approve';
  judgementComment.value = ownJudgement.value?.comment || '';
  confirmWithdraw.value = false;
}, { immediate: true });
const saveJudgement = () => emit('judgement', { action: ownJudgement.value ? 'update' : 'create', decision: decision.value, comment: judgementComment.value });
const comment = ref('');
const action = ref(null);
const labels = { judgement_created: 'OC Judgement Recorded', judgement_updated: 'OC Judgement Changed', judgement_withdrawn: 'OC Judgement Withdrawn', request_revision: 'Request Revision', forward: 'Forward to OC Chairs', approve: 'Approve', submitted: 'Submitted', resubmitted: 'Resubmitted', revision_requested: 'Revision Requested', forwarded: 'Forwarded to OC Chairs', approved: 'Approved' };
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
        <p v-if="entry.decision">Round {{ entry.review_round }}: {{ decisionLabels[entry.decision] }}</p>
      </li>
    </ol>
    <div v-if="request.judgements?.length || request.status === 'pending_oc_review'" class="space-y-2">
      <h3>OC Judgements — Recommendation only</h3>
      <p>Core interprets these recommendations and makes the final decision. No vote count is required.</p>
      <p v-if="!request.judgements?.some(j => j.review_round === request.review_round)">No judgements in the current round.</p>
      <div v-for="judgement in request.judgements" :key="judgement.id" class="border rounded p-2">
        <strong>{{ judgement.reviewer }}: {{ decisionLabels[judgement.decision] }}</strong>
        <p>Round {{ judgement.review_round }}{{ judgement.review_round === request.review_round ? ' (current)' : ' (historical)' }} · {{ new Date(judgement.updated_at).toLocaleString() }}</p>
        <p class="whitespace-pre-wrap">{{ judgement.comment }}</p>
      </div>
    </div>
    <fieldset v-if="request.can_judge" :disabled="busy" class="space-y-2 border rounded p-3">
      <legend>OC Judgement — Recommendation only</legend>
      <p>Your decision does not change the EP's official status. Comments are shared with the EP.</p>
      <label for="oc-judgement-decision">Decision</label>
      <select id="oc-judgement-decision" v-model="decision"><option v-for="(label, value) in decisionLabels" :key="value" :value="value">{{ label }}</option></select>
      <label for="oc-judgement-comment" class="block">Optional comment</label>
      <textarea id="oc-judgement-comment" v-model="judgementComment" maxlength="10000" rows="3" class="w-full border rounded p-2" />
      <button type="button" class="btn" @click="saveJudgement">{{ ownJudgement ? 'Change Decision' : 'Submit Decision' }}</button>
      <button v-if="ownJudgement" type="button" class="btn" @click="confirmWithdraw = true">Withdraw Decision</button>
    </fieldset>
    <template v-if="request.review_actions?.length">
      <h3>Core Final Decision</h3>
      <p>Core Final Approval changes the EP status to inactive.</p>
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
    <ModalDialog v-model="confirmWithdraw" title="Withdraw OC Judgement" :hide-close="busy" size="sm">
      <p>Withdraw your current recommendation? Its history will be retained and the EP status will remain unchanged.</p>
      <button type="button" class="btn" :disabled="busy" @click="emit('judgement', { action: 'withdraw' })">Confirm Withdrawal</button>
      <button type="button" class="btn" :disabled="busy" @click="confirmWithdraw = false">Cancel</button>
    </ModalDialog>
  </section>
</template>
