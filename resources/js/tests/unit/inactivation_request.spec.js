import { mount, flushPromises } from '@vue/test-utils';
import { vi, describe, it, expect, beforeEach } from 'vitest';
import InactivationRequest from '@/components/groups/InactivationRequest.vue';
import { api } from '@/http';
import SearchSelect from '@/components/forms/SearchSelect.vue';
import ContactListSelector from '@/components/forms/ContactListSelector.vue';
import InactivationParentSelect from '@/components/groups/InactivationParentSelect.vue';
import InactivationTextField from '@/components/groups/InactivationTextField.vue';
import ModalDialog from '@/components/ModalDialog.vue';
import InactivationReviewPanel from '@/components/groups/InactivationReviewPanel.vue';

vi.mock('@/http', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
const draft = () => ({
  upload_max_kb: 6144, uuid: 'request', status: 'draft', version: 1, can_edit: true, can_delete: true, documents: [],
  answers: { group_name: 'Test panel', affiliation_id: '123', parent_name: '', request_date: '2026-11-10',
    liaisons: [], transfer_planned: 'yes', receiving_group_id: null,
    receiving_name: '', receiving_liaisons: [], transfer_attestation: false, no_transfer_attestation: false,
    public_text: '', materials_access: '', publications: [], continuing_members: [] },
});
const options = { members: [{ id: 7, member_id: 7, person_id: 17, name: 'Test Liaison', role: 'Grant Liaison', email: 'liaison@example.org' }], receiving_groups: [{ id: 9, name: 'Receiving EP', affiliation_id: '50049', parent_name: 'Receiving CDWG' }], receiving_members: [], receiving_liaison_suggestions: [] };
const button = (wrapper, text) => wrapper.findAll('button').find(b => b.text().toLowerCase() === text.toLowerCase());
async function render(data = draft(), isGcep = true) {
  api.get.mockImplementation(url => Promise.resolve({ data: url.endsWith('/options') ? options : { data, can_start: true } }));
  const wrapper = mount(InactivationRequest, { props: { group: { uuid: 'group', is_gcep: isGcep } }, global: { stubs: { RichTextEditor: { props: ['modelValue'], template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' } } } });
  await flushPromises();
  return wrapper;
}
beforeEach(() => vi.resetAllMocks());

describe('Inactivation request', () => {
  it('posts OC judgements separately without emitting group approval', async () => {
    const data = { ...draft(), status: 'pending_oc_review', can_edit: false, can_judge: true, review_round: 1, review_actions: [], judgements: [] };
    const wrapper = await render(data);
    api.post.mockResolvedValue({ data: { data: { ...data, version: 2 } } });
    wrapper.findComponent(InactivationReviewPanel).vm.$emit('judgement', { action: 'create', decision: 'approve', comment: '' });
    await flushPromises();
    expect(api.post).toHaveBeenCalledWith('/api/groups/group/inactivation-request/judgements', { version: 1, action: 'create', decision: 'approve', comment: '' });
    expect(wrapper.emitted('approved')).toBeUndefined();
    expect(wrapper.text()).toContain('EP status has not changed');
    wrapper.unmount();
  });
  async function chooseReport(wrapper, file = new File(['report'], 'report.txt', { type: 'text/plain' })) {
    await button(wrapper, 'E. Final curation report').trigger('click');
    Object.defineProperty(wrapper.find('input[type="file"]').element, 'files', { configurable: true, value: [file] });
  }

  it('uploads a report without replacing unsaved answers and lists its download', async () => {
    const data = draft();
    const wrapper = await render(data);
    await wrapper.find('input[type="date"]').setValue('2026-12-01');
    await chooseReport(wrapper);
    api.post.mockResolvedValue({ data: { data: { ...data, version: 2, documents: [{ uuid: 'doc', filename: 'report.txt', download_url: '/documents/doc' }] } } });
    await button(wrapper, 'Upload report').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Report uploaded');
    expect(wrapper.find('a[href="/documents/doc"]').text()).toBe('report.txt');
    expect(api.post.mock.calls[0][2].headers['Content-Type']).toBe('multipart/form-data');
    await button(wrapper, 'A. Contact information').trigger('click');
    expect(wrapper.find('input[type="date"]').element.value).toBe('2026-12-01');
    wrapper.unmount();
  });

  it.each([[403, 'Permission denied'], [413, 'exceeds the server upload limit'], [419, 'session has expired'], [500, 'server was unable to store'], [422, 'Unsupported file type']])('explains upload HTTP %s and preserves existing reports', async (status, message) => {
    const data = { ...draft(), documents: [{ uuid: 'old', filename: 'existing.pdf', download_url: '/documents/old' }] };
    const wrapper = await render(data);
    await chooseReport(wrapper);
    api.post.mockRejectedValue({ response: { status, data: { message: 'Private exception detail', ...(status === 422 ? { errors: { file: ['Unsupported file type'] } } : {}) } } });
    await button(wrapper, 'Upload report').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain(message);
    expect(wrapper.text()).not.toContain('Private exception detail');
    expect(wrapper.find('a[href="/documents/old"]').exists()).toBe(true);
    wrapper.unmount();
  });

  it('checks report size against the backend-provided limit before uploading', async () => {
    const wrapper = await render({ ...draft(), upload_max_kb: 1 });
    await chooseReport(wrapper, new File(['x'.repeat(1025)], 'report.txt', { type: 'text/plain' }));
    await button(wrapper, 'Upload report').trigger('click');
    expect(api.post).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('exceeds the permitted size');
    wrapper.unmount();
  });

  it('posts reviewer decisions with the version and refreshes the approved group', async () => {
    const data = { ...draft(), status: 'submitted', can_edit: false, can_delete: false, review_actions: ['approve'] };
    const wrapper = await render(data);
    api.post.mockResolvedValue({ data: { data: { ...data, status: 'approved', version: 2, review_actions: [] } } });
    wrapper.findComponent(InactivationReviewPanel).vm.$emit('review', { action: 'approve', comment: 'Complete.' });
    await flushPromises();
    expect(api.post).toHaveBeenCalledWith('/api/groups/group/inactivation-request/review', { version: 1, action: 'approve', comment: 'Complete.' });
    expect(wrapper.emitted('approved')).toHaveLength(1);
    expect(wrapper.text()).toContain('Status: Approved');
    expect(wrapper.find('fieldset').element.disabled).toBe(true);
    wrapper.unmount();
  });

  it('allows corrections but not deletion when revisions were requested', async () => {
    const data = { ...draft(), status: 'revision_requested', review_stage: 'oc', can_delete: false };
    const wrapper = await render(data);
    expect(wrapper.text()).toContain('Resubmission will return to OC Chairs review');
    expect(button(wrapper, 'Save changes')).toBeDefined();
    await button(wrapper, 'G. Additional opportunities').trigger('click');
    expect(button(wrapper, 'Resubmit request')).toBeDefined();
    expect(button(wrapper, 'Delete Draft')).toBeUndefined();
    expect(wrapper.find('fieldset').element.disabled).toBe(false);
    wrapper.unmount();
  });

  it('loads editing choices when an administrator requests revisions', async () => {
    const data = { ...draft(), status: 'submitted', can_edit: false, can_delete: false, review_actions: ['request_revision'] };
    const wrapper = await render(data);
    expect(api.get).not.toHaveBeenCalledWith('/api/groups/group/inactivation-request/options');
    api.post.mockResolvedValue({ data: { data: { ...data, status: 'revision_requested', can_edit: true, version: 2, review_actions: [] } } });
    wrapper.findComponent(InactivationReviewPanel).vm.$emit('review', { action: 'request_revision', comment: 'Clarify.' });
    await flushPromises();
    expect(api.get).toHaveBeenCalledWith('/api/groups/group/inactivation-request/options');
    expect(wrapper.findComponent(ContactListSelector).props('members')).toEqual(options.members);
    wrapper.unmount();
  });

  it('refreshes the compact publication list without losing other edits', async () => {
    const data = draft();
    data.answers.publications = [{ publication_id: 'paper', pmid: '123', pmcid: 'PMC123', title: 'Paper', pmc_compliant: 'unknown' }];
    const wrapper = await render(data);
    await wrapper.find('input[type="date"]').setValue('2026-12-01');
    await button(wrapper, 'F. Publications').trigger('click');
    expect(wrapper.find('table').text()).toContain('PMC123');
    expect(wrapper.find('table input').exists()).toBe(false);
    expect(wrapper.find('a').attributes('href')).toBe('/groups/group?tab=publications');
    await wrapper.find('select').setValue('yes');
    await wrapper.find('input[type="checkbox"]').setValue(true);
    api.post.mockImplementation((url, payload) => Promise.resolve({ data: { data: { ...data, version: 2, answers: { ...data.answers, publications: payload.publications, publications_acknowledged: false } } } }));
    await button(wrapper, 'Refresh publications').trigger('click');
    await flushPromises();
    expect(api.post.mock.calls[0][1].publications[0].pmc_compliant).toBe('yes');
    expect(wrapper.find('select').element.value).toBe('yes');
    expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(false);
    await button(wrapper, 'A. Contact information').trigger('click');
    expect(wrapper.find('input[type="date"]').element.value).toBe('2026-12-01');
    wrapper.unmount();
  });

  it('keeps rich text across sections and manual contacts exclusive to section G', async () => {
    const wrapper = await render();
    expect(wrapper.findComponent(ContactListSelector).props('allowManual')).toBe(false);
    await button(wrapper, 'B. Transfer panel').trigger('click');
    expect(wrapper.findComponent(ContactListSelector).props('allowManual')).toBe(false);
    await button(wrapper, 'C. Public-facing text').trigger('click');
    wrapper.findComponent(InactivationTextField).vm.$emit('update:modelValue', '**History**');
    await button(wrapper, 'D. Notes and recordings').trigger('click');
    wrapper.findComponent(InactivationTextField).vm.$emit('update:modelValue', '[Notes](https://example.org)');
    await button(wrapper, 'C. Public-facing text').trigger('click');
    expect(wrapper.findComponent(InactivationTextField).props('modelValue')).toBe('**History**');
    await button(wrapper, 'D. Notes and recordings').trigger('click');
    expect(wrapper.findComponent(InactivationTextField).props('modelValue')).toBe('[Notes](https://example.org)');
    await button(wrapper, 'G. Additional opportunities').trigger('click');
    expect(wrapper.findComponent(ContactListSelector).props('allowManual')).toBe(true);
    await button(wrapper, 'E. Final curation report').trigger('click');
    expect(wrapper.text()).toContain('maximum 6 MB');
    wrapper.unmount();
  });

  it('does not refresh or expose publication editing for submitted snapshots', async () => {
    const data = draft();
    data.status = 'submitted'; data.can_edit = false;
    const wrapper = await render(data);
    await button(wrapper, 'F. Publications').trigger('click');
    expect(button(wrapper, 'Refresh publications')).toBeUndefined();
    expect(wrapper.text()).toContain('No publications are recorded');
    expect(api.post).not.toHaveBeenCalled();
    wrapper.unmount();
  });

  it('renders submitted rich text safely without an editor', () => {
    const wrapper = mount(InactivationTextField, { props: { disabled: true, label: 'Public text', modelValue: '**History** <script>alert(1)</script>' } });
    expect(wrapper.find('strong').text()).toBe('History');
    expect(wrapper.find('script').exists()).toBe(false);
    expect(wrapper.find('[contenteditable]').exists()).toBe(false);
    wrapper.unmount();
  });

  it.each(['gcep', 'vcep', 'scvcep'])('shows live %s information without changing saved draft parents', async type => {
    const data = draft();
    data.answers.parent_group_id = 30; data.answers.parent_name = 'Legacy chosen parent';
    data.group_summary = { name: 'Current GPM panel', affiliation_id: '456', parent_name: 'Actual parent', parent_type: type === 'scvcep' ? 'sccdwg' : 'cdwg' };
    const wrapper = await render(data, type === 'gcep');
    expect(wrapper.find('[data-testid="group-summary"]').text()).toContain('Current GPM panel');
    expect(wrapper.find('[data-testid="group-summary"]').text()).toContain(type === 'scvcep' ? 'SC-CDWG' : 'CDWG');
    expect(wrapper.findComponent(InactivationParentSelect).exists()).toBe(false);
    expect(wrapper.findComponent(ContactListSelector).props('disabled')).toBe(false);
    api.put.mockImplementation((url, payload) => Promise.resolve({ data: { data: { ...data, answers: payload.answers } } }));
    await button(wrapper, 'Save draft').trigger('click'); await flushPromises();
    expect(api.put.mock.calls[0][1].answers.parent_group_id).toBe(30);
    wrapper.unmount();
  });

  it('updates receiving summaries and displays missing parents without parent selectors', async () => {
    const wrapper = await render();
    await button(wrapper, 'B. Transfer panel').trigger('click');
    const select = () => wrapper.findAllComponents(SearchSelect).find(s => s.props('placeholder').includes('panels'));
    select().vm.$emit('update:modelValue', options.receiving_groups[0]); await flushPromises();
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('Receiving CDWG');
    select().vm.$emit('update:modelValue', { id: 10, name: 'New SC panel', parent_type: 'sccdwg' }); await flushPromises();
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('New SC panel');
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('SC-CDWG');
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('Not assigned.');
    expect(wrapper.findComponent(InactivationParentSelect).exists()).toBe(false);
    wrapper.unmount();
  });

  it('keeps submitted summaries historical and liaison selectors disabled', async () => {
    const data = { ...draft(), status: 'submitted', can_edit: false, can_delete: false };
    data.answers.parent_name = 'Historical parent';
    data.group_summary = { name: 'Changed current group', parent_name: 'New parent' };
    const wrapper = await render(data);
    expect(wrapper.find('[data-testid="group-summary"]').text()).toContain('Historical parent');
    expect(wrapper.find('[data-testid="group-summary"]').text()).not.toContain('Changed current group');
    expect(wrapper.findComponent(ContactListSelector).props('disabled')).toBe(true);
    wrapper.unmount();
  });

  it('labels nested and attachment errors, links sections and clears only corrected fields', async () => {
    const wrapper = await render();
    api.put.mockRejectedValue({ response: { data: { errors: {
      'answers.liaisons.0.email': ['Invalid email.'], public_text: ['This is required.'], final_report: ['Upload a report.'],
    } } } });
    await button(wrapper, 'Save draft').trigger('click'); await flushPromises();
    expect(wrapper.find('[role="alert"]').text()).toContain('A. Contact Information \u2014 EP Grant Liaisons \u2014 #1 / email');
    expect(wrapper.findAll('.section-error')).toHaveLength(3);
    await wrapper.find('[role="alert"]').findAll('button')[1].trigger('click');
    expect(wrapper.find('h3').text()).toBe('C. Public-facing Text');
    wrapper.findComponent(InactivationTextField).vm.$emit('update:modelValue', 'Explanation'); await flushPromises();
    expect(wrapper.findAll('.section-error')).toHaveLength(2);
    expect(wrapper.find('[role="alert"]').text()).toContain('E. Final Curation Report \u2014 Final curation report');
    wrapper.unmount();
  });

  it('uses existing action styles and preserves confirmation cancellation', async () => {
    const wrapper = await render();
    expect(button(wrapper, 'Previous').element.disabled).toBe(true);
    expect(button(wrapper, 'Save draft').classes()).toContain('gray');
    expect(button(wrapper, 'Delete Draft').classes()).toContain('red');
    await button(wrapper, 'G. Additional opportunities').trigger('click');
    expect(button(wrapper, 'Next').element.disabled).toBe(true);
    expect(button(wrapper, 'Submit request').classes()).toContain('blue');
    await button(wrapper, 'Submit request').trigger('click');
    expect(button(wrapper, 'Confirm submission').classes()).toContain('blue');
    await button(wrapper, 'Keep editing').trigger('click');
    expect(button(wrapper, 'Confirm submission')).toBeUndefined();
    expect(api.post).not.toHaveBeenCalled();
    wrapper.unmount();
  });

  it.each(['cdwg', 'sccdwg'])('filters %s parent choices and locks read-only snapshots', async type => {
    const parents = [{ id: 1, name: 'CDWG', type: 'cdwg' }, { id: 2, name: 'SC-CDWG', type: 'sccdwg' }];
    const wrapper = mount(InactivationParentSelect, { props: { id: null, name: null, type, options: parents } });
    expect(wrapper.findComponent(SearchSelect).props('options')).toEqual(parents.filter(p => p.type === type));
    expect(wrapper.text()).toContain(`Parent ${type === 'sccdwg' ? 'SC-CDWG' : 'CDWG'} (if applicable)`);
    await wrapper.setProps({ id: 1, name: 'Snapshot', readonly: true });
    expect(wrapper.findComponent(SearchSelect).exists()).toBe(false);
    expect(wrapper.text()).toContain('Snapshot');
    wrapper.unmount();
  });

  it('clears a parent with the dropdown X without a duplicate clear button', async () => {
    const wrapper = mount(InactivationParentSelect, { props: { id: 1, name: 'Parent', options: [{ id: 1, name: 'Parent', type: 'cdwg' }] } });
    expect(button(wrapper, 'Clear parent selection')).toBeUndefined();
    await wrapper.find('.remove-btn').trigger('click');
    expect(wrapper.emitted('select').at(-1)[0]).toBeNull();
    wrapper.unmount();
  });

  it('offers only Yes/No for drafts and preserves historical Unknown on submitted forms', async () => {
    const data = draft();
    data.answers.publications = [{ publication_id: 'paper', title: 'Paper', pmcid: 'PMC123', pmc_compliant: 'no' }];
    const wrapper = await render(data);
    await button(wrapper, 'F. Publications').trigger('click');
    expect(wrapper.findAll('select option').map(o => o.text())).toEqual(['Yes', 'No']);
    expect(wrapper.find('select').element.value).toBe('no');
    wrapper.unmount();
    data.status = 'submitted'; data.can_edit = false;
    data.answers.publications[0].pmc_compliant = 'unknown';
    const readonly = await render(data);
    await button(readonly, 'F. Publications').trigger('click');
    expect(readonly.find('table').text()).toContain('Unknown');
    expect(readonly.find('table select').exists()).toBe(false);
    readonly.unmount();
  });

  it('starts a draft only when requested and populates a selected liaison', async () => {
    const wrapper = await render(null);
    expect(api.post).not.toHaveBeenCalled();
    api.post.mockResolvedValue({ data: { data: draft() } });
    await button(wrapper, 'Start Inactivation Request').trigger('click');
    await flushPromises();
    expect(wrapper.find('fieldset').attributes()).not.toHaveProperty('disabled');
    expect(button(wrapper, 'Save draft').attributes()).not.toHaveProperty('disabled');
    wrapper.findComponent(ContactListSelector).findComponent(SearchSelect).vm.setSelection(options.members[0]);
    await flushPromises();
    expect(wrapper.find('table').text()).toContain('Test Liaison');
    expect(wrapper.find('table').text()).toContain('Grant Liaison');
    expect(wrapper.find('table').text()).toContain('liaison@example.org');
    wrapper.unmount();
  });

  it('saves edits before submission and locks the submitted form', async () => {
    const wrapper = await render();
    await wrapper.find('input[type="date"]').setValue('2026-12-02');
    api.put.mockImplementation((url, payload) => Promise.resolve({ data: { data: { ...draft(), answers: payload.answers, version: 2 } } }));
    api.post.mockResolvedValue({ data: { data: { ...draft(), status: 'submitted', can_edit: false, version: 3 } } });
    await button(wrapper, 'G. Additional opportunities').trigger('click');
    await button(wrapper, 'Submit request').trigger('click');
    await button(wrapper, 'Confirm submission').trigger('click');
    await flushPromises();
    expect(api.put.mock.calls[0][1].answers.request_date).toBe('2026-12-02');
    expect(api.post).toHaveBeenCalledWith('/api/groups/group/inactivation-request/submit', { version: 2 });
    expect(wrapper.text()).toContain('This request is read-only.');
    expect(button(wrapper, 'Save draft')).toBeUndefined();
    expect(wrapper.find('fieldset').attributes()).toHaveProperty('disabled');
    wrapper.unmount();
  });

  it('shows no-transfer acknowledgement only for variant panels', async () => {
    const wrapper = await render(draft(), false);
    await button(wrapper, 'Next').trigger('click');
    await wrapper.find('select').setValue('no');
    expect(wrapper.text()).toContain('downgraded from 3 stars to 1 star');
    expect(wrapper.text()).not.toContain('Add receiving liaison');
    wrapper.unmount();
  });

  it('retains edits and displays submission validation errors', async () => {
    const wrapper = await render();
    api.put.mockResolvedValue({ data: { data: { ...draft(), version: 2 } } });
    api.post.mockRejectedValue({ response: { data: { errors: { final_report: ['Upload a report.'] } } } });
    await button(wrapper, 'G. Additional opportunities').trigger('click');
    await button(wrapper, 'Submit request').trigger('click');
    await button(wrapper, 'Confirm submission').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').text()).toContain('Upload a report.');
    expect(button(wrapper, 'Save draft')).toBeDefined();
    wrapper.unmount();
  });

  it('keeps approved requests visible and read-only', async () => {
    const wrapper = await render({ ...draft(), status: 'approved', can_edit: false });
    expect(wrapper.text()).toContain('Status: Approved');
    expect(button(wrapper, 'Start Inactivation Request')).toBeUndefined();
    expect(api.get).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('has a distinct active section and supports Previous/Next', async () => {
    const wrapper = await render();
    expect(button(wrapper, 'A. Contact information').classes()).toContain('section-active');
    await button(wrapper, 'Next').trigger('click');
    expect(button(wrapper, 'B. Transfer panel').attributes('aria-current')).toBe('step');
    expect(button(wrapper, 'A. Contact information').classes()).not.toContain('section-active');
    await button(wrapper, 'Previous').trigger('click');
    expect(button(wrapper, 'A. Contact information').attributes('aria-current')).toBe('step');
    wrapper.unmount();
  });

  it('prefills receiving details once and preserves contact changes when transfer is toggled', async () => {
    const wrapper = await render(draft(), false);
    api.get.mockResolvedValue({ data: { ...options, receiving_members: options.members, receiving_liaison_suggestions: options.members } });
    await button(wrapper, 'Next').trigger('click');
    const selector = wrapper.findAllComponents(SearchSelect).find(s => s.props('placeholder').includes('panels'));
    selector.vm.$emit('update:modelValue', options.receiving_groups[0]);
    await flushPromises();
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('Receiving CDWG');
    expect(wrapper.find('dl').text()).toContain('50049');
    expect(wrapper.find('dl input').exists()).toBe(false);
    expect(wrapper.findComponent(ContactListSelector).props('modelValue')).toHaveLength(1);
    await wrapper.find('table button').trigger('click');
    await wrapper.find('select').setValue('no');
    await wrapper.find('select').setValue('yes');
    expect(wrapper.findComponent(ContactListSelector).props('modelValue')).toHaveLength(0);
    expect(wrapper.find('[data-testid="receiving-summary"]').text()).toContain('Receiving CDWG');
    wrapper.unmount();
  });

  it('normalizes old single-contact drafts and does not replace selections with defaults', async () => {
    const legacy = draft();
    delete legacy.answers.liaisons;
    legacy.answers.liaison = { name: 'Legacy', email: 'old@example.org' };
    const wrapper = await render(legacy);
    expect(wrapper.find('table').text()).toContain('old@example.org');
    await wrapper.find('table button').trigger('click');
    api.put.mockImplementation((url, payload) => Promise.resolve({ data: { data: { ...draft(), answers: payload.answers, version: 2 } } }));
    await button(wrapper, 'Save draft').trigger('click');
    await flushPromises();
    expect(api.put.mock.calls[0][1].answers.liaisons).toEqual([]);
    expect(api.put.mock.calls[0][1].answers).not.toHaveProperty('liaison');
    expect(wrapper.find('table').exists()).toBe(false);
    wrapper.unmount();
  });

  it('never exposes start or edit controls to a read-only user', async () => {
    api.get.mockResolvedValue({ data: { data: null, can_start: false } });
    const wrapper = mount(InactivationRequest, { props: { group: { uuid: 'group', is_gcep: true } } });
    await flushPromises();
    expect(button(wrapper, 'Start Inactivation Request')).toBeUndefined();
    expect(api.post).not.toHaveBeenCalled();
    wrapper.unmount();
    const readonly = await render({ ...draft(), can_edit: false });
    expect(readonly.findComponent(SearchSelect).exists()).toBe(false);
    expect(button(readonly, 'Save draft')).toBeUndefined();
    expect(readonly.find('fieldset').attributes()).toHaveProperty('disabled');
    readonly.unmount();
  });

  it('confirms deletion, permits cancellation, and returns to Start after success', async () => {
    const wrapper = await render();
    await button(wrapper, 'Delete Draft').trigger('click');
    expect(wrapper.findComponent(ModalDialog).props('modelValue')).toBe(true);
    expect(wrapper.findComponent(ModalDialog).text()).toContain('permanently deleted');
    expect(api.delete).not.toHaveBeenCalled();
    await button(wrapper, 'Cancel').trigger('click');
    expect(wrapper.findComponent(ModalDialog).props('modelValue')).toBe(false);
    expect(api.delete).not.toHaveBeenCalled();
    await button(wrapper, 'Delete Draft').trigger('click');
    api.delete.mockResolvedValue({ data: { can_start: true } });
    await button(wrapper, 'Permanently Delete Draft').trigger('click');
    await flushPromises();
    expect(api.delete).toHaveBeenCalledWith('/api/groups/group/inactivation-request', { data: { uuid: 'request', version: 1 } });
    expect(button(wrapper, 'Start Inactivation Request')).toBeDefined();
    expect(button(wrapper, 'Delete Draft')).toBeUndefined();
    expect(wrapper.findComponent(ModalDialog).props('modelValue')).toBe(false);
    expect(document.body.style.overflow).not.toBe('hidden');
    api.post.mockResolvedValue({ data: { data: { ...draft(), uuid: 'replacement' } } });
    await button(wrapper, 'Start Inactivation Request').trigger('click');
    await flushPromises();
    expect(button(wrapper, 'Save draft')).toBeDefined();
    wrapper.unmount();
  });

  it.each(['submitted', 'revision_requested', 'pending_oc_review', 'approved'])('hides deletion for %s requests', async status => {
    const wrapper = await render({ ...draft(), status, can_edit: false, can_delete: false });
    expect(button(wrapper, 'Delete Draft')).toBeUndefined();
    wrapper.unmount();
  });

  it('hides deletion from unauthorized users and retains a draft after deletion failure', async () => {
    const readonly = await render({ ...draft(), can_edit: false, can_delete: false });
    expect(button(readonly, 'Delete Draft')).toBeUndefined();
    readonly.unmount();
    const wrapper = await render();
    await button(wrapper, 'Delete Draft').trigger('click');
    api.delete.mockRejectedValue({ response: { data: { message: 'This request changed. Reload it before deleting.' } } });
    await button(wrapper, 'Permanently Delete Draft').trigger('click');
    await flushPromises();
    expect(wrapper.findComponent(ModalDialog).text()).toContain('Reload it before deleting');
    expect(button(wrapper, 'Save draft')).toBeDefined();
    expect(button(wrapper, 'Start Inactivation Request')).toBeUndefined();
    await button(wrapper, 'Cancel').trigger('click');
    wrapper.unmount();
  });
});

describe('Contact list selector', () => {
  it('searches names/emails, prevents duplicate members, and keeps reference data', async () => {
    const wrapper = mount(ContactListSelector, { props: { modelValue: [], members: options.members } });
    const selector = wrapper.findComponent(SearchSelect);
    expect(selector.props('searchFunction')('liaison@example')).toEqual(options.members);
    expect(selector.props('searchFunction')('Test')).toEqual(options.members);
    selector.vm.setSelection(options.members[0]);
    await flushPromises();
    const selected = wrapper.emitted('update:modelValue')[0][0];
    expect(selected[0]).toMatchObject({ member_id: 7, person_id: 17, role: 'Grant Liaison' });
    await wrapper.setProps({ modelValue: selected });
    expect(wrapper.findComponent(SearchSelect).props('searchFunction')('Test')).toEqual([]);
    wrapper.findComponent(SearchSelect).vm.setSelection(options.members[0]);
    await flushPromises();
    expect(wrapper.emitted('update:modelValue')).toHaveLength(1);
    await wrapper.find('table button').trigger('click');
    expect(wrapper.emitted('update:modelValue').at(-1)[0]).toEqual([]);
    wrapper.unmount();
  });

  it('adds compact manual contacts and prevents changes while disabled', async () => {
    const wrapper = mount(ContactListSelector, { props: { modelValue: [], members: [], allowManual: true } });
    await button(wrapper, 'Add manual contact').trigger('click');
    await wrapper.find('[aria-label="Manual contact name"]').setValue('Manual Liaison');
    await wrapper.find('[aria-label="Manual contact email"]').setValue('manual@example.org');
    await button(wrapper, 'Add contact').trigger('click');
    const selected = wrapper.emitted('update:modelValue')[0][0];
    expect(selected[0]).toMatchObject({ member_id: null, person_id: null, name: 'Manual Liaison', email: 'manual@example.org' });
    await wrapper.setProps({ modelValue: selected, disabled: true });
    expect(wrapper.find('table').text()).toContain('Manual Liaison');
    expect(wrapper.find('button').exists()).toBe(false);
    expect(wrapper.findComponent(SearchSelect).exists()).toBe(false);
    wrapper.unmount();
  });
});
