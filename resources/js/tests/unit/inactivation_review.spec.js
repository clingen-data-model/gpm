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
