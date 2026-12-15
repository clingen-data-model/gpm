import { beforeEach, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import router from '@/router'
import store from '@/store'
import CoiAlert from '@/components/alerts/CoiAlert.vue'
import CoiList from '@/components/people/CoiList.vue'

vi.mock('@/store', () => ({ default: {
    dispatch: vi.fn(), commit: vi.fn(),
    getters: { isAuthed: true, currentUser: {} },
} }))
vi.mock('@/views/Coi.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/views/LoginPage.vue', () => ({ default: { template: '<div />' } }))

beforeEach(async () => {
    store.getters.isAuthed = true
    store.getters.currentUser = {
        profileIncomplete: true, hasPendingCois: true,
        person: { coc: { status: 'missing' } },
    }
    await router.push('/about')
    vi.clearAllMocks()
})

it.each(['curated-disease-entity', 'outdated-or-unrelated-slug'])(
    'redirects legacy navigation for %s before rendering, preserving query and hash', async slug => {
        await router.push(`/expert-panels/${slug}/coi/group-code?source=email#form`)
        expect(router.currentRoute.value.name).toBe('coi')
        expect(router.currentRoute.value.fullPath).toBe('/coi/group-code?source=email#form')
        expect(window.location.pathname).toBe('/coi/group-code')
        expect(router.currentRoute.value.params).toEqual({ code: 'group-code' })
        expect(store.dispatch).toHaveBeenCalledWith('checkAuth')
    },
)

it.each(['/coi/group-code', '/expert-panels/panel/coi/group-code'])(
    'requires login and retains a canonical return URL from %s', async path => {
        store.getters.isAuthed = false
        await router.push(path)
        expect(router.currentRoute.value.name).toBe('login')
        expect(router.currentRoute.value.query.redirect).toBe('/coi/group-code')
        store.getters.isAuthed = true
        await router.push(router.currentRoute.value.query.redirect)
        expect(router.currentRoute.value.fullPath).toBe('/coi/group-code')
    },
)

it('keeps legacy named navigation compatible', async () => {
    await router.push({ name: 'alt-coi', params: { name: 'panel', code: 'another-code' } })
    expect(router.currentRoute.value.fullPath).toBe('/coi/another-code')
})

it('generates alert and person-list URLs from each membership group code', () => {
    for (const code of ['first-code', 'second-code']) {
        const membership = { group: { coi_code: code, display_name: 'Display Name' } }
        const wrapper = shallowMount(CoiAlert, {
            props: { membership },
            global: { stubs: {
                StaticAlert: { template: '<div><slot /></div>' },
                RouterLink: { name: 'RouterLink', props: ['to'], template: '<a />' },
                IconCoi: true,
            } },
        })
        expect(router.resolve(wrapper.findComponent({ name: 'RouterLink' }).props('to')).href).toBe(`/coi/${code}`)
        const list = CoiList.setup({ person: { memberships: [] } })
        expect(router.resolve(list.getCoiRoute(membership)).href).toBe(`/coi/${code}`)
        wrapper.unmount()
    }
})
