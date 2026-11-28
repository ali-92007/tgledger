import { reactive } from 'vue'
import { api } from './api'

export const store = reactive({
  me: null,
  people: null, // null = not loaded yet
  toast: null,
})

export async function loadMe() {
  store.me = await api.get('/me')
}

export async function loadPeople() {
  store.people = (await api.get('/people')).people
}

export const refreshAll = () => Promise.all([loadMe(), loadPeople()])

let timer
export function toast(message, tone = '') {
  store.toast = { message, tone }
  clearTimeout(timer)
  timer = setTimeout(() => (store.toast = null), 2800)
}
