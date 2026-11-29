import { createRouter, createWebHashHistory } from 'vue-router'
import Home from './views/Home.vue'
import Feed from './views/Feed.vue'
import Shared from './views/Shared.vue'
import SharedDetail from './views/SharedDetail.vue'
import Person from './views/Person.vue'
import Approvals from './views/Approvals.vue'
import Plans from './views/Plans.vue'
import PlanDetail from './views/PlanDetail.vue'

// Hash history: works from a static folder (public/app/) with no server rewrites.
export default createRouter({
  history: createWebHashHistory(),
  routes: [
    { path: '/', component: Home, meta: { tab: 'people' } },
    { path: '/feed', component: Feed, meta: { tab: 'feed' } },
    { path: '/shared', component: Shared, meta: { tab: 'shared' } },
    { path: '/plans', component: Plans, meta: { tab: 'plans' } },
    { path: '/plans/:id(\\d+)', component: PlanDetail },
    { path: '/shared-plans/:id(\\d+)', component: PlanDetail, props: { friend: true } },
    { path: '/people/:id(\\d+)', component: Person },
    { path: '/shared/:id(\\d+)', component: SharedDetail },
    { path: '/approvals', component: Approvals },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
  scrollBehavior: () => ({ top: 0 }),
})
