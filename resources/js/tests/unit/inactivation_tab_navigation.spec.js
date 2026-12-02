import { mount, flushPromises } from '@vue/test-utils';
import { createRouter, createMemoryHistory } from 'vue-router';
import { expect, it } from 'vitest';
import TabsContainer from '@/components/TabsContainer.vue';
import TabItem from '@/components/TabItem.vue';

async function render(query, aliases = { 'inactivation-request': 'inactivation request' }) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/groups/:uuid', component: { template: '<div />' } }] });
  await router.push(`/groups/g?tab=${query}&keep=value`);
  await router.isReady();
  const wrapper = mount({
    components: { TabsContainer, TabItem }, data: () => ({ aliases }),
    template: '<TabsContainer :tab-aliases="aliases"><TabItem label="Summary">Summary content</TabItem><TabItem label="Publications">Publication content</TabItem><TabItem label="Inactivation Request">Request content</TabItem></TabsContainer>',
  }, { global: { plugins: [router] } });
  await flushPromises();
  return { wrapper, router };
}

it.each(['inactivation+request', 'inactivation%20request', 'inactivation-request'])('opens the requested tab for %s and writes the canonical query', async query => {
  const { wrapper, router } = await render(query);
  expect(wrapper.find('li.active').text()).toBe('Inactivation Request');
  expect(wrapper.find('.tab-content').text()).toBe('Request content');
  expect(router.currentRoute.value.query).toEqual({ tab: 'inactivation request', keep: 'value' });
  expect(router.resolve({ path: '/groups/g', query: { tab: 'inactivation request' } }).href).toBe('/groups/g?tab=inactivation+request');
  if (query === 'inactivation-request') expect(router.currentRoute.value.fullPath).toContain('tab=inactivation+request');
  await router.push('/groups/g?tab=publications');
  await flushPromises();
  expect(wrapper.find('li.active').text()).toBe('Publications');
  wrapper.unmount();
});

it('keeps unrelated tab routing unchanged and aliases opt-in', async () => {
  const { wrapper, router } = await render('publications', {});
  expect(wrapper.find('li.active').text()).toBe('Publications');
  await router.push('/groups/g?tab=inactivation-request');
  await flushPromises();
  expect(wrapper.find('li.active').text()).toBe('Publications');
  await wrapper.findAll('li')[2].trigger('click');
  await flushPromises();
  expect(router.currentRoute.value.query.tab).toBe('inactivation request');
  wrapper.unmount();
});
