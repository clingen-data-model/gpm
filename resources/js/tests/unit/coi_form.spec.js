import { beforeEach, expect, it, vi } from 'vitest'
import { shallowMount, flushPromises } from '@vue/test-utils'
import Coi from '@/views/Coi.vue'
import coiStore from '@/store/coi_store'
import api from '@/http/api'

vi.mock('@/store', () => ({ default: {} }))
vi.mock('@/http/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

beforeEach(() => vi.clearAllMocks())

function render() {
    api.get.mockResolvedValue({ data: { display_name: 'Group from code' } })
    api.post.mockResolvedValue({ data: { message: 'COI response stored.' } })
    const dispatch = vi.fn(async (action, payload) => {
        if (action === 'storeCoi') return coiStore.actions.storeCoi({}, payload)
    })
    const push = vi.fn()
    const commit = vi.fn()
    const wrapper = shallowMount(Coi, {
        props: { code: 'group-code' },
        global: {
            mocks: {
                $store: { dispatch, commit, getters: { currentUser: { person: { memberships: [{
                    id: 42, group: { coi_code: 'group-code' },
                    latest_coi: { version: '2.0.0', data: { coi: 0, coi_attestation: 1, data_policy_attestation: 1 } },
                }] } } } },
                $router: { push },
            },
            stubs: ['card', 'input-row', 'button-row', 'note'],
        },
    })
    return { wrapper, dispatch, push, commit }
}

it('loads group and previous answers by code and submits through the unchanged endpoint', async () => {
    const { wrapper, dispatch, push } = render()
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/api/coi/group-code/group')
    expect(wrapper.vm.groupName).toBe('Group from code')
    expect(wrapper.vm.response.coi).toBe(0)
    expect(wrapper.vm.response.coi_attestation).toBeNull()
    expect(wrapper.vm.response.data_policy_attestation).toBeNull()
    wrapper.vm.response.coi_attestation = 1
    wrapper.vm.response.data_policy_attestation = 1
    await wrapper.vm.storeResponse()
    expect(api.post).toHaveBeenCalledWith('/api/coi/group-code', {
        coi: 0, coi_attestation: 1, data_policy_attestation: 1, group_member_id: 42,
    })
    expect(dispatch).toHaveBeenCalledWith('forceGetCurrentUser')
    expect(push).toHaveBeenCalledWith({ name: 'Dashboard' })
    wrapper.unmount()
})

it('keeps validation errors on the form without navigating away', async () => {
    const { wrapper, push } = render()
    await flushPromises()
    const errors = { coi_attestation: ['The coi attestation must be accepted.'] }
    api.post.mockRejectedValue({ response: { status: 422, data: { errors } } })
    await wrapper.vm.storeResponse()
    expect(wrapper.vm.errors).toEqual(errors)
    expect(push).not.toHaveBeenCalled()
    expect(wrapper.vm.saving).toBe(false)
    wrapper.unmount()
})
