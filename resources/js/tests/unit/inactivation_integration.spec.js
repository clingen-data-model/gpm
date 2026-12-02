import { mount, flushPromises } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SubmitterInformation from '@/components/annual_update/SubmitterInformation.vue';
import ApplicationActivity from '@/components/dashboard/ApplicationActivity.vue';
import AnnualUpdateForm from '@/views/AnnualUpdateForm.vue';
import { api } from '@/http';

const { push } = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }));
vi.mock('@/http', () => ({ api: { get: vi.fn(), put: vi.fn() }, isValidationError: () => true }));
vi.mock('@/auth_utils', () => ({ hasRole: () => false, hasPermission: () => true }));
vi.mock('@/utils.js', () => ({ featureIsEnabled: () => true }));
vi.mock('@/components/expert_panels/ApplicationSection.vue', () => ({ default: { template: '<section><slot /></section>' } }));
const inputRow = { props: ['modelValue', 'label', 'options', 'disabled'], template: '<div>{{ label }}<span v-for="o in options">{{ o.label || o.value }}</span></div>' };
const render = (type, inactivation = {}, completed = false) => mount(SubmitterInformation, {
  props: { modelValue: { completed_at: completed ? '2025-01-01' : null, data: { ep_activity: 'inactive', submitted_inactive_form: 'yes' }, expert_panel: { is_gcep: type === 'gcep', is_vcep: type === 'vcep', is_scvcep: type === 'scvcep', group: { members: [], coordinators: [] } } }, errors: {}, inactivation },
  global: { stubs: { 'input-row': inputRow, 'dictionary-row': { template: '<div><slot /></div>' } } },
});
beforeEach(() => vi.resetAllMocks());

describe('Annual Update inactivation', () => {
  it.each(['gcep', 'vcep', 'scvcep'])('shows the activity question for %s without creating on selection', type => {
    const wrapper = render(type, { can_create: true });
    expect(wrapper.text()).toContain('What is the current activity status');
    expect(wrapper.text()).toContain(type === 'gcep' ? 'planning to reconvene' : 'maintain its variant classifications');
    expect(wrapper.text()).toContain('A draft will be created when you save');
    expect(wrapper.text()).toContain('Historical Annual Update answer');
    expect(api.put).not.toHaveBeenCalled();
    expect(wrapper.findAllComponents(inputRow).some(c => c.props('label')?.startsWith('Have you submitted'))).toBe(false);
    wrapper.unmount();
  });

  it('shows existing status and link instead of promising another draft', () => {
    const wrapper = render('vcep', { status: 'approved', url: '/groups/g?tab=inactivation+request' }, true);
    expect(wrapper.text()).toContain('Current Inactivation Request status: Approved');
    expect(wrapper.find('a').attributes('href')).toBe('/groups/g?tab=inactivation+request');
    expect(wrapper.text()).not.toContain('A draft will be created');
    expect(wrapper.findAllComponents(inputRow).every(c => c.props('disabled'))).toBe(true);
    wrapper.unmount();
  });

  it('explains the coordinator handoff for Annual Update editors without creation rights', () => {
    const wrapper = render('scvcep', { can_create: false });
    expect(wrapper.text()).toContain('Your Annual Update can be saved');
    expect(wrapper.text()).toContain('Ask an EP Coordinator');
    wrapper.unmount();
  });

  it('uses save response context without overwriting newer unsaved answers', async () => {
    const ctx = { annualUpdate: { id: 1, data: { goals: 'Unsaved newer goal' } }, group: { uuid: 'g' } };
    api.put.mockResolvedValue({ data: { data: { goals: 'Old goal' }, inactivation: { status: 'draft', url: '/groups/g?tab=inactivation+request' } } });
    await AnnualUpdateForm.methods.persistDraft.call(ctx, { data: { goals: 'Old goal' } });
    expect(ctx.inactivation.status).toBe('draft');
    expect(ctx.annualUpdate.data.goals).toBe('Unsaved newer goal');
  });
});

it('combines dashboard rows, navigates directly, and never renders voting controls for inactivation', async () => {
  const rows = [
    { activity_id: 'inactivation:r', activity_type: 'inactivation', uuid: 'g', submission: { type: { name: 'Inactivation Request' }, status: { name: 'Pending OC Review' } } },
    { activity_id: 'application:g', activity_type: 'application', uuid: 'g', submission: { judgements: [], status: { name: 'Under Chair Review' } } },
  ];
  api.get.mockResolvedValue({ data: { data: rows } });
  const table = { props: ['data', 'fields'], template: '<div><section v-for="item in data" :key="item.activity_id" @click="$emit(\'row-click\', item)"><slot name="cell-actions" :item="item" /></section></div>' };
  const wrapper = mount(ApplicationActivity, { props: { user: { person: { id: 1 } } }, global: { stubs: { 'data-table': table, 'router-link': { name: 'TestRouteLink', props: ['to'], template: '<a :href="to"><slot /></a>' }, popper: { template: '<div class="voting"><slot /></div>' }, badge: true } } });
  await flushPromises();
  expect(wrapper.findComponent(table).props('data')).toHaveLength(2);
  expect(wrapper.findAll('section')[0].find('.voting').exists()).toBe(false);
  expect(wrapper.findAll('section')[1].find('.voting').exists()).toBe(true);
  expect(wrapper.findComponent({ name: 'TestRouteLink' }).props('to')).toEqual({ path: '/groups/g', query: { tab: 'inactivation request' } });
  await wrapper.findAll('section')[0].trigger('click');
  expect(push).toHaveBeenCalledWith({ path: '/groups/g', query: { tab: 'inactivation request' } });
  await wrapper.findAll('section')[1].trigger('click');
  expect(push).toHaveBeenCalledWith({ name: 'ApplicationDetail', params: { uuid: 'g' } });
  wrapper.unmount();
});
