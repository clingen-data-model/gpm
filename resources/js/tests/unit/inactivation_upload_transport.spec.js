import { mount, flushPromises } from '@vue/test-utils';
import { expect, it } from 'vitest';
import InactivationRequest from '@/components/groups/InactivationRequest.vue';
import { api } from '@/http';

it('sends the actual report as multipart data through the configured Axios client', async () => {
  const original = api.defaults.adapter;
  let upload;
  const item = { uuid: 'request', status: 'draft', version: 1, can_edit: true, documents: [], upload_max_kb: 6144,
    answers: { group_name: 'Panel', liaisons: [], publications: [], continuing_members: [] } };
  api.defaults.adapter = async config => {
    if (config.url.endsWith('/documents')) upload = config;
    return { status: 200, statusText: 'OK', headers: {}, config, data: config.url.endsWith('/options')
      ? { members: [], receiving_groups: [] } : { data: item } };
  };
  let wrapper;
  try {
    wrapper = mount(InactivationRequest, { props: { group: { uuid: 'group', is_gcep: true } } });
    await flushPromises();
    await wrapper.findAll('button').find(b => b.text() === 'E. Final curation report').trigger('click');
    const file = new File(['report contents'], 'report.txt', { type: 'text/plain' });
    Object.defineProperty(wrapper.find('input[type="file"]').element, 'files', { value: [file] });
    await wrapper.findAll('button').find(b => b.text() === 'Upload report').trigger('click');
    await flushPromises();
    expect(upload.data).toBeInstanceOf(FormData);
    expect(upload.data.get('file')).toBe(file);
    expect(upload.data.get('version')).toBe('1');
    expect(upload.headers.get('Content-Type')).not.toContain('application/json');
  } finally {
    wrapper?.unmount();
    api.defaults.adapter = original;
  }
});
