import { mount } from '@vue/test-utils';
import { describe, it, expect } from 'vitest';
import InactivationReviewPanel from '@/components/groups/InactivationReviewPanel.vue';
import ModalDialog from '@/components/ModalDialog.vue';

const button = (wrapper, label) => wrapper.findAll('button').find(b => b.text() === label);
const request = (actions = []) => ({ version: 4, review_actions: actions, history: [
  { id: 2, action: 'revision_requested', reviewer: 'Reviewer', comment: '<script>alert(1)</script>', created_at: '2026-11-30T12:00:00Z' },
  { id: 1, action: 'submitted', reviewer: 'Coordinator', created_at: '2026-11-29T12:00:00Z' },
] });

describe('Inactivation review', () => {
  it.each(['approve', 'approve-after-revisions', 'request-revisions'])('records %s as a recommendation through a separate event', async decision => {
    const wrapper = mount(InactivationReviewPanel, { props: { request: { ...request(), status: 'pending_oc_review', can_judge: true, review_round: 1, judgements: [] } } });
    expect(wrapper.text()).toContain('Recommendation only');
    expect(button(wrapper, 'Approve')).toBeUndefined();
    await wrapper.find('#oc-judgement-decision').setValue(decision);
    await wrapper.find('#oc-judgement-comment').setValue('My recommendation');
    await button(wrapper, 'Submit Decision').trigger('click');
    expect(wrapper.emitted('judgement')[0]).toEqual([{ action: 'create', decision, comment: 'My recommendation' }]);
    expect(wrapper.emitted('review')).toBeUndefined();
    wrapper.unmount();
  });

  it('allows changing or withdrawing only the current own judgement and preserves old rounds', async () => {
    const item = { ...request(), status: 'pending_oc_review', can_judge: true, review_round: 2, judgements: [
      { id: 1, review_round: 1, is_mine: true, reviewer: 'Chair', decision: 'approve', comment: 'Old', updated_at: '2026-12-01' },
      { id: 2, review_round: 2, is_mine: true, reviewer: 'Chair', decision: 'request-revisions', comment: 'Current', updated_at: '2026-12-01' },
    ] };
    const wrapper = mount(InactivationReviewPanel, { props: { request: item } });
    expect(wrapper.text()).toContain('Round 1 (historical)');
    expect(wrapper.find('#oc-judgement-comment').element.value).toBe('Current');
    await button(wrapper, 'Change Decision').trigger('click');
    expect(wrapper.emitted('judgement')[0][0].action).toBe('update');
    await button(wrapper, 'Withdraw Decision').trigger('click');
    await button(wrapper, 'Confirm Withdrawal').trigger('click');
    expect(wrapper.emitted('judgement')[1]).toEqual([{ action: 'withdraw' }]);
    await wrapper.setProps({ request: { ...item, version: 5, judgements: [item.judgements[0]] } });
    expect(button(wrapper, 'Submit Decision')).toBeDefined();
    expect(button(wrapper, 'Change Decision')).toBeUndefined();
    wrapper.unmount();
  });

  it('separates Core final actions from judgements for a dual-role reviewer', async () => {
    const wrapper = mount(InactivationReviewPanel, { props: { request: { ...request(['approve', 'request_revision']), can_judge: true, status: 'pending_oc_review', judgements: [], review_round: 1 } } });
    expect(wrapper.text()).toContain('Core Final Approval');
    await button(wrapper, 'Submit Decision').trigger('click');
    expect(wrapper.emitted('review')).toBeUndefined();
    await button(wrapper, 'Approve').trigger('click');
    await button(wrapper, 'Confirm Approve').trigger('click');
    expect(wrapper.emitted('review')[0][0].action).toBe('approve');
    wrapper.unmount();
  });
  it('renders shared history safely and hides decisions from readers', () => {
    const wrapper = mount(InactivationReviewPanel, { props: { request: request() } });
    expect(wrapper.findAll('li')[0].text()).toContain('Revision Requested');
    expect(wrapper.text()).toContain('<script>alert(1)</script>');
    expect(wrapper.find('script').exists()).toBe(false);
    expect(wrapper.find('textarea').exists()).toBe(false);
    expect(button(wrapper, 'Approve')).toBeUndefined();
    wrapper.unmount();
  });

  it('requires a revision comment and confirmation before emitting a decision', async () => {
    const wrapper = mount(InactivationReviewPanel, { props: { request: request(['request_revision', 'forward', 'approve']) } });
    await button(wrapper, 'Request Revision').trigger('click');
    expect(wrapper.findComponent(ModalDialog).props('modelValue')).toBe(true);
    expect(button(wrapper, 'Confirm Request Revision').element.disabled).toBe(true);
    expect(wrapper.emitted('review')).toBeUndefined();
    await button(wrapper, 'Cancel').trigger('click');
    await wrapper.find('textarea').setValue('Please clarify the report.');
    await button(wrapper, 'Request Revision').trigger('click');
    await button(wrapper, 'Confirm Request Revision').trigger('click');
    expect(wrapper.emitted('review')[0]).toEqual([{ action: 'request_revision', comment: 'Please clarify the report.' }]);
    await wrapper.setProps({ request: { ...request(), version: 5 } });
    expect(wrapper.findComponent(ModalDialog).props('modelValue')).toBe(false);
    wrapper.unmount();
  });

  it('uses stage-specific server actions and explains final approval', async () => {
    const wrapper = mount(InactivationReviewPanel, { props: { request: request(['request_revision', 'approve']) } });
    expect(button(wrapper, 'Forward to OC Chairs')).toBeUndefined();
    await button(wrapper, 'Approve').trigger('click');
    expect(wrapper.text()).toContain('immediately become inactive');
    await wrapper.setProps({ busy: true });
    expect(button(wrapper, 'Confirm Approve').element.disabled).toBe(true);
    await wrapper.setProps({ busy: false, errors: { version: ['Reload before reviewing.'] } });
    expect(wrapper.text()).toContain('Reload before reviewing.');
    await button(wrapper, 'Confirm Approve').trigger('click');
    expect(wrapper.emitted('review')[0][0].action).toBe('approve');
    wrapper.unmount();
  });
});
