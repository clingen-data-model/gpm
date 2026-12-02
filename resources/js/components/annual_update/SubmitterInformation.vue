<script>
import mirror from '@/composables/setup_working_mirror'
import ApplicationSection from '@/components/expert_panels/ApplicationSection.vue'

export default {
    name: 'SubmitterInformation',
    components: {
        ApplicationSection
    },
    props: {
        ...mirror.props,
        inactivation: { type: Object, default: () => ({}) },
        errors: {
            type: Object,
            required: true
        },
    },
    emits: [ ...mirror.emits, ],
    setup(props, context) {
        const {workingCopy} = mirror.setup(props, context);

        return {
            workingCopy
        }
    },
    data () {
        return {
            grants: ['Broad/Geisinger', 'Stanford/Baylor', 'UNC', 'Unsure'],
            gcepActivityOptions: [
                {value: 'active', label: 'Active - Group meets on a routine basis and/or is on hiatus but planning to reconvene to recurate.'},
                {value: 'inactive', label: 'Inactive - The group is no longer routinely meeting, and plans to, or has, transferred the responsibility of re-curating has been to a different GCEP.'}
            ]
        };
    },
    computed: {
        activityOptions () {
            return this.workingCopy.expert_panel.is_gcep ? this.gcepActivityOptions : [
                { value: 'active', label: 'Active - The group continues to maintain its variant classifications, plans to resume activities, or intends to expand its scope.' },
                { value: 'inactive', label: 'Inactive - The group has completed its initial scope of work and does not plan to continue maintaining its classifications or expand its scope.' },
            ];
        },
        inactivationStatus () {
            return { draft: 'Draft', submitted: 'Submitted', revision_requested: 'Revision Requested', pending_oc_review: 'Pending OC Review', approved: 'Approved' }[this.inactivation.status];
        },
        members () {
            return this.workingCopy.expert_panel.group.members.filter(m => m !== null);
        },
        coordinators () {
            return this.workingCopy.expert_panel.group.coordinators.filter(coordinator => coordinator.end_date == null);
        },
        isComplete () {
            return Boolean(this.modelValue.completed_at);
        }
    }
}
</script>
<template>
  <ApplicationSection title="Submitter Information">
    <dictionary-row label="Expert Panel">
      {{ workingCopy.expert_panel.display_name }}
    </dictionary-row>
    <dictionary-row label="Affilation ID">
      {{ workingCopy.affiliation_id }}
    </dictionary-row>

    <input-row
      v-model="workingCopy.submitter_id"
      label="Submitting member"
      type="select"
      :options="members.map(m => ({value: m.id, label:m.person.name}))"
      :errors="errors.submitter_id"
      :disabled="isComplete"
    />

    <dictionary-row label="EP Coordinator(s)">
      <span
        v-for="coordinator in coordinators"
        :key="coordinator.id" class="csv-item"
      >{{ coordinator.person.name }}</span>
      <span v-if="coordinators.length == 0" class="text-red-600">No coordinators on file for this expert panel.</span>
    </dictionary-row>

    <input-row
      v-model="workingCopy.data.grant"
      label="Liaising ClinGen grant"
      type="select"
      :options="grants.map(g => ({value: g, label: g}))"
      :errors="errors.grant"
      :disabled="isComplete"
    />

    <input-row
      v-model="workingCopy.data.ep_activity"
      label="What is the current activity status of the EP?"
      type="radio-group"
      :options="activityOptions"
      vertical
      :errors="errors.ep_activity"
      :disabled="isComplete"
    />

    <div v-if="inactivation.url" class="ml-4 p-2">
      <p>Current Inactivation Request status: {{ inactivationStatus }}</p>
      <a :href="inactivation.url" class="underline">View Inactivation Request</a>
    </div>
    <p v-else-if="workingCopy.data.ep_activity === 'inactive' && !isComplete" class="ml-4 alert-warning p-2 rounded-lg">
      An Inactivation Request is required to formally change your Expert Panel's status.
      <span v-if="inactivation.can_create">A draft will be created when you save this Annual Update.</span>
      <span v-else>Your Annual Update can be saved. Ask an EP Coordinator, Super User, or Super Admin to start the Inactivation Request.</span>
    </p>
    <p v-if="workingCopy.data.submitted_inactive_form" class="ml-4 p-2">
      Historical Annual Update answer — submitted inactive form: {{ workingCopy.data.submitted_inactive_form }}.
    </p>
  </ApplicationSection>
</template>
<style scoped>
    .csv-item:after {
        content: ', ';
    }
    .csv-item:last-child:after {
        content: '';
    }
</style>
<style lang="postcss" scoped>
    .input-row .label-container label {
        font-weight: bold;
    }
</style>
