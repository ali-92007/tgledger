<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import TopBar from '../components/TopBar.vue'
import Icon from '../components/Icon.vue'
import Sheet from '../components/Sheet.vue'
import Ledger from '../components/Ledger.vue'
import EntrySheet from '../components/EntrySheet.vue'
import NameSheet from '../components/NameSheet.vue'
import OrganizationInvoiceSheet from '../components/OrganizationInvoiceSheet.vue'
import { api } from '../api'
import { store, refreshAll, toast } from '../store'
import { fmt, num, tone, ownerWord, ownerSentence, monthYearFa } from '../format'
import { confirmDialog, copyText, shareLink } from '../tg'

const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id))

const person = ref(null)
const rows = ref([])
const page = ref(1)
const pages = ref(1)
const loading = ref(true)
const error = ref('')
const sheet = ref(null) // add | sub | rename | more | invite | members | settle | invoice | invoice-note
const scope = ref('open') // open | all | <settlement id>
const settle = ref({ ok: false })
const settlements = ref([])
const settleTitle = ref('')
const settleBusy = ref(false)
const settleError = ref('')
const inviteUrl = ref('')
const members = ref([])
const invoiceNote = ref('')
const invoiceNoteBusy = ref(false)
const invoiceNoteError = ref('')
const reminderBusy = ref(false)
const trustBusy = ref(false)

async function load(p = 1) {
  try {
    const res = await api.get(`/people/${id.value}`, { page: p, scope: scope.value })
    person.value = res.person
    members.value = res.members || []
    settle.value = res.settle
    settlements.value = res.settlements
    rows.value = p === 1 ? res.transactions.rows : [...rows.value, ...res.transactions.rows]
    page.value = res.transactions.page
    pages.value = res.transactions.pages
    error.value = ''
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
watch(id, () => {
  scope.value = 'open'
  load()
})

function pick(v) {
  if (scope.value === v) return
  scope.value = v
  rows.value = []
  loading.value = true
  load()
}

const scopeLabel = computed(() => {
  if (scope.value === 'open') return 'جاری'
  if (scope.value === 'all') return 'همه‌ی دوره‌ها'
  return settlements.value.find((x) => String(x.id) === String(scope.value))?.title || 'تسویه'
})
const current = computed(() => settlements.value.find((x) => String(x.id) === String(scope.value)))

function openSettle() {
  settleTitle.value = `تسویه ${monthYearFa()}`
  settleError.value = ''
  sheet.value = 'settle'
}

async function doSettle() {
  settleError.value = ''
  settleBusy.value = true
  try {
    await api.post(`/people/${id.value}/settle`, { title: settleTitle.value })
    sheet.value = null
    toast('تسویه ثبت شد؛ حساب از صفر شروع می‌شود')
    scope.value = 'open'
    await Promise.all([load(), refreshAll()])
  } catch (e) {
    settleError.value = e.message
  } finally {
    settleBusy.value = false
  }
}

const b = computed(() => person.value?.balance ?? 0)

async function saved(res) {
  sheet.value = null
  toast(`ثبت شد — مانده: ${fmt(res.balance)} تومان ${ownerWord(res.balance)}`)
  await Promise.all([load(), refreshAll()])
}

async function voidTx(r) {
  try {
    const res = await api.post(`/transactions/${r.id}/void`)
    toast(`لغو شد — مانده: ${fmt(res.balance)} تومان`)
    await Promise.all([load(), refreshAll()])
  } catch (e) {
    toast(e.message, 'err')
  }
}

async function renamed(p) {
  sheet.value = null
  person.value = { ...person.value, ...p }
  await refreshAll()
  toast(person.value.contact_type === 'organization' ? 'اطلاعات سازمان ذخیره شد' : 'نام تغییر کرد')
}

async function makeInvite() {
  try {
    inviteUrl.value = (await api.post(`/people/${id.value}/invite`)).url
    sheet.value = 'invite'
  } catch (e) {
    sheet.value = null
    toast(e.message, 'err')
  }
}

async function removeMember(member) {
  const memberName = [member.first_name, member.last_name].filter(Boolean).join(' ') || `@${member.username || member.id}`
  if (!(await confirmDialog(`دسترسی ${memberName} به سازمان قطع شود؟`))) return
  try {
    const res = await api.post(`/people/${id.value}/members/${member.id}/remove`)
    members.value = res.members
    person.value = { ...person.value, member_count: res.members.length, linked: res.members.length > 0 }
    toast('دسترسی عضو قطع شد')
    refreshAll()
  } catch (e) {
    toast(e.message, 'err')
  }
}

async function toggleTrusted(member) {
  trustBusy.value = true
  try {
    const res = await api.post(`/people/${id.value}/members/${member.id}/trust`, { trusted: !member.trusted })
    members.value = res.members
    toast(member.trusted ? 'اعتماد این عضو لغو شد' : 'این عضو معتمد شد')
  } catch (e) {
    toast(e.message, 'err')
  } finally {
    trustBusy.value = false
  }
}

async function unlink() {
  sheet.value = null
  if (!(await confirmDialog(`اتصال ${person.value.name} قطع شود؟ دیگر حسابش را نمی‌بیند.`))) return
  await api.post(`/people/${id.value}/unlink`)
  toast('اتصال قطع شد')
  load()
  refreshAll()
}

async function toggleNotify() {
  const res = await api.post(`/people/${id.value}/update`, { notify: !person.value.notify })
  person.value = res.person
  toast(res.person.notify ? 'اعلان‌ها روشن شد' : 'اعلان‌ها خاموش شد')
  sheet.value = null
}

async function sendReminder() {
  if (!(await confirmDialog(`یادآوری دوستانهٔ ماندهٔ ${fmt(b.value)} تومان برای ${person.value.name} ارسال شود؟ حداکثر هر ۲۴ ساعت یک‌بار ممکن است.`))) return
  reminderBusy.value = true
  try {
    const result = await api.post(`/people/${id.value}/remind`)
    toast(result.sent_count > 0
      ? `یادآوری برای ${num(result.sent_count)} از ${num(result.recipient_count)} نفر ارسال شد`
      : 'پیام نرسید؛ شاید اعضا هنوز ربات را شروع نکرده‌اند', result.sent_count > 0 ? '' : 'err')
  } catch (e) {
    toast(e.message, 'err')
  } finally {
    reminderBusy.value = false
  }
}

function editInvoiceNote() {
  invoiceNote.value = person.value.invoice_note || ''
  invoiceNoteError.value = ''
  sheet.value = 'invoice-note'
}

async function saveInvoiceNote() {
  invoiceNoteBusy.value = true
  invoiceNoteError.value = ''
  try {
    const res = await api.post(`/people/${id.value}/update`, { invoice_note: invoiceNote.value })
    person.value = res.person
    sheet.value = null
    toast('توضیحات پیش‌فرض فاکتور ذخیره شد')
  } catch (e) {
    invoiceNoteError.value = e.message
  } finally {
    invoiceNoteBusy.value = false
  }
}

async function invoiceCreated(result) {
  sheet.value = null
  toast(`فاکتور ${result.invoice_no} ثبت شد · ${fmt(result.total)} تومان`)
  await Promise.all([load(), refreshAll()])
}

async function exportFile(format = 'excel') {
  sheet.value = null
  try {
    await api.post('/export', { contact_id: id.value, scope: scope.value, format })
    toast(`${format === 'pdf' ? 'PDF' : 'اکسل'} «${scopeLabel.value}» در چت ربات ارسال شد`)
  } catch (e) {
    toast(e.message, 'err')
  }
}

async function remove() {
  sheet.value = null
  if (!(await confirmDialog(`«${person.value.name}» حذف شود؟ تاریخچه نگه داشته می‌شود.`))) return
  await api.post(`/people/${id.value}/delete`)
  await refreshAll()
  toast('حذف شد')
  router.replace('/')
}

async function copyInvite() {
  await copyText(inviteUrl.value)
  toast('لینک کپی شد')
}
</script>

<template>
  <TopBar :title="person?.name || ''">
    <button v-if="person" class="icon-btn" aria-label="گزینه‌ها" @click="sheet = 'more'"><Icon name="more" /></button>
  </TopBar>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="loading" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else-if="person">
    <section class="hero">
      <div class="who">
        <template v-if="person.contact_type === 'organization'">سازمان · {{ num(person.member_count) }} عضو</template>
        <template v-else>{{ person.linked ? `متصل به ${person.linked_name}` : 'مانده حساب' }}</template>
      </div>
      <div class="big" :class="'t-' + tone(b)">
        {{ b === 0 ? 'تسویه' : fmt(b) }}<small v-if="b !== 0">تومان {{ ownerWord(b) }}</small>
      </div>
      <p class="sentence">{{ ownerSentence(person.name, b) }}</p>
      <img v-if="person.contact_type === 'organization' && person.logo_data" class="org-logo" :src="person.logo_data" :alt="`لوگوی ${person.name}`" />
      <p v-if="person.contact_type === 'organization' && (person.phone || person.address)" class="org-details">
        <span v-if="person.phone">تماس: {{ person.phone }}</span>
        <span v-if="person.address">{{ person.address }}</span>
      </p>
    </section>

    <button v-if="person.contact_type === 'organization'" class="btn btn-accent full" style="margin: 8px 18px 0; width: calc(100% - 36px)" @click="sheet = 'invoice'">
      <Icon name="plus" />صدور فاکتور چندقلمی
    </button>

    <div class="actions">
      <button class="btn btn-accent grow" @click="sheet = 'add'"><Icon name="plus" />افزودن</button>
      <button class="btn btn-ghost grow" @click="sheet = 'sub'"><Icon name="minus" />کسر</button>
    </div>
    <button v-if="person.linked && b > 0" class="btn btn-ghost full reminder-button" :disabled="reminderBusy" @click="sendReminder">
      <Icon name="bell" />{{ reminderBusy ? 'در حال ارسال…' : 'یادآوری دوستانه به طرف حساب' }}
    </button>

    <button v-if="settle.ok && scope === 'open'" class="settle-cta" @click="openSettle">
      <Icon name="check" />
      <span><b>حساب صفر شده — ثبت تسویه</b><small>{{ num(settle.open_count) }} تراکنش جاری بایگانی می‌شود و دفتر از نو شروع می‌شود</small></span>
    </button>

    <div v-if="settlements.length" class="periods" role="tablist" aria-label="دوره‌های حساب">
      <button class="chip" :class="{ on: scope === 'open' }" role="tab" @click="pick('open')">جاری</button>
      <button v-for="st in settlements" :key="st.id" class="chip" :class="{ on: String(scope) === String(st.id) }" role="tab" @click="pick(st.id)">{{ st.title }}</button>
      <button class="chip" :class="{ on: scope === 'all' }" role="tab" @click="pick('all')">همه</button>
    </div>
    <p v-if="current" class="period-note">
      <b>{{ current.title }}</b> · {{ current.day }} · {{ num(current.tx_count) }} تراکنش
      <span v-if="current.from"> · از {{ current.from }} تا {{ current.to }}</span>
    </p>

    <template v-if="rows.length">
      <Ledger :rows="rows" :can-void="scope === 'open'" @void="voidTx" />
      <button v-if="page < pages" class="more-link" @click="load(page + 1)">نمایش قدیمی‌تر</button>
    </template>
    <div v-else-if="scope === 'open' && settlements.length" class="empty">
      <strong>از آخرین تسویه تراکنش جدیدی نیست</strong>
      ردیف‌های قبلی در «{{ settlements[0].title }}» بایگانی شده‌اند؛ از نوار بالا هر دوره را ببین یا اکسلش را بگیر.
    </div>
    <div v-else class="empty">
      <strong>هنوز تراکنشی نیست</strong>
      با «افزودن» یا «کسر» اولین ردیف دفتر را بساز.
    </div>
  </template>

  <EntrySheet v-if="sheet === 'add' || sheet === 'sub'" :person="person" :type="sheet" @close="sheet = null" @saved="saved" />
  <NameSheet v-if="sheet === 'rename'" :person="person" @close="sheet = null" @saved="renamed" />
  <OrganizationInvoiceSheet v-if="sheet === 'invoice'" :person="person" @close="sheet = null" @saved="invoiceCreated" />

  <Sheet v-if="sheet === 'more'" :title="person.name" @close="sheet = null">
    <button class="menu-item" @click="sheet = 'rename'"><Icon name="edit" />{{ person.contact_type === 'organization' ? 'اطلاعات سازمان' : 'تغییر نام' }}</button>
    <button v-if="person.contact_type === 'organization' || !person.linked" class="menu-item" @click="makeInvite">
      <Icon name="link" />{{ person.contact_type === 'organization' ? 'دعوت عضو سازمان' : 'لینک دعوت (دوستت حسابش را ببیند)' }}
    </button>
    <button v-if="person.contact_type === 'organization' || person.linked" class="menu-item" @click="sheet = 'members'">
      <Icon name="people" />{{ person.contact_type === 'organization' ? `اعضا و معتمدان سازمان (${num(person.member_count)})` : 'مدیریت معتمد' }}
    </button>
    <button v-if="person.contact_type === 'organization'" class="menu-item" @click="editInvoiceNote">
      <Icon name="edit" />توضیحات پیش‌فرض فاکتور
    </button>
    <template v-if="person.linked">
      <button class="menu-item" @click="toggleNotify"><Icon name="bell" />اعلان به {{ person.contact_type === 'organization' ? 'اعضا' : 'او' }}: {{ person.notify ? 'روشن' : 'خاموش' }}</button>
      <button v-if="person.contact_type !== 'organization'" class="menu-item" @click="unlink"><Icon name="close" />قطع اتصال</button>
    </template>
    <button class="menu-item" @click="exportFile"><Icon name="sheet" />اکسل «{{ scopeLabel }}» در چت ربات</button>
    <button v-if="person.contact_type === 'organization'" class="menu-item" @click="exportFile('pdf')"><Icon name="sheet" />PDF «{{ scopeLabel }}» در چت ربات</button>
    <button v-if="settle.ok" class="menu-item" @click="openSettle"><Icon name="check" />تسویه حساب با عنوان</button>
    <button class="menu-item danger" @click="remove"><Icon name="trash" />حذف شخص</button>
  </Sheet>

  <Sheet v-if="sheet === 'invoice-note'" title="توضیحات پیش‌فرض فاکتور" @close="sheet = null">
    <form @submit.prevent="saveInvoiceNote">
      <p class="muted" style="margin-bottom: 10px">این متن در فاکتورهای سازمان نمایش داده می‌شود، مگر اینکه برای همان تراکنش توضیح جداگانه بنویسی. می‌توانی شماره کارت یا اطلاعات پرداخت را اینجا ذخیره کنی.</p>
      <label class="label" for="org-invoice-note">توضیحات</label>
      <textarea id="org-invoice-note" v-model="invoiceNote" class="field" maxlength="1000" rows="5" />
      <p v-if="invoiceNoteError" class="err" role="alert">{{ invoiceNoteError }}</p>
      <button class="btn btn-accent full" :disabled="invoiceNoteBusy">{{ invoiceNoteBusy ? 'در حال ذخیره…' : 'ذخیره' }}</button>
    </form>
  </Sheet>

  <Sheet v-if="sheet === 'settle'" title="تسویه حساب" @close="sheet = null">
    <p class="muted" style="margin-bottom: 4px">فقط وقتی مانده صفر است ممکن است. تراکنش‌های فعلی با این عنوان بایگانی می‌شوند؛ صورت‌حساب و اکسل بعدی فقط ردیف‌های جدید را نشان می‌دهد و هر وقت خواستی همین عنوان را از لیست انتخاب می‌کنی.</p>
    <form @submit.prevent="doSettle">
      <label class="label" for="stl">عنوان تسویه</label>
      <input id="stl" v-model="settleTitle" class="field" maxlength="80" autocomplete="off" />
      <p v-if="settleError" class="err" role="alert">{{ settleError }}</p>
      <button class="btn btn-accent full" :disabled="settleBusy || !settleTitle.trim()">{{ settleBusy ? 'در حال ثبت…' : 'ثبت تسویه' }}</button>
    </form>
  </Sheet>

  <Sheet v-if="sheet === 'invite'" title="لینک دعوت" @close="sheet = null">
    <p class="muted" style="margin-bottom: 10px">
      این لینک {{ person.contact_type === 'organization' ? 'برای یک عضو' : 'فقط برای دوستت' }} است؛ ۷ روز اعتبار دارد و یک‌بار مصرف است.
      {{ person.contact_type === 'organization' ? 'برای هر عضو لینک جداگانه بساز.' : '' }}
      او فقط همین حساب را می‌بیند و برای ثبت پرداخت به تایید تو نیاز دارد.
    </p>
    <div class="linkbox">{{ inviteUrl }}</div>
    <div class="actions" style="padding: 14px 0 0">
      <button class="btn btn-accent grow" @click="shareLink(inviteUrl, `${person.contact_type === 'organization' ? 'دعوت به سازمان' : 'حساب ما در دفتر حساب'}: ${person.name}`)">ارسال در تلگرام</button>
      <button class="btn btn-ghost grow" @click="copyInvite">کپی لینک</button>
    </div>
  </Sheet>

  <Sheet v-if="sheet === 'members'" :title="person.contact_type === 'organization' ? `اعضای ${person.name}` : `معتمد ${person.name}`" @close="sheet = null">
    <p class="muted" style="margin-top: 0">
      معتمد می‌تواند مستقیم به حساب مبلغ اضافه یا از آن کم کند؛ در سازمان، امکان صدور فاکتور هم دارد.
    </p>
    <div v-if="!members.length" class="empty" style="padding: 20px">
      <strong>{{ person.contact_type === 'organization' ? 'هنوز عضوی دعوت نشده' : 'هنوز دوستی به حساب وصل نیست' }}</strong>
      برای اضافه کردن معتمد، ابتدا از منو لینک دعوت بساز و حساب دوستت را متصل کن.
    </div>
    <div v-else class="list">
      <div v-for="m in members" :key="m.id" class="row org-member">
        <span class="who">
          <span class="name" style="display: block">{{ [m.first_name, m.last_name].filter(Boolean).join(' ') || `@${m.username || m.id}` }}</span>
          <span class="sub">{{ m.username ? '@' + m.username : `شناسه ${m.id}` }} · {{ m.trusted ? 'معتمد' : 'فقط مشاهده و اعلام پرداخت' }}</span>
        </span>
        <div class="actions" style="padding: 0; gap: 6px">
          <button class="mini" type="button" :disabled="trustBusy" @click="toggleTrusted(m)">{{ m.trusted ? 'لغو اعتماد' : 'اعتماد' }}</button>
          <button v-if="person.contact_type === 'organization'" class="mini" type="button" @click="removeMember(m)">قطع دسترسی</button>
        </div>
      </div>
    </div>
  </Sheet>
</template>

<style scoped>
.org-logo {
  width: 72px;
  height: 72px;
  margin: 12px auto 0;
  object-fit: contain;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: var(--surface);
}
.org-details {
  display: grid;
  gap: 3px;
  color: var(--muted);
  font-size: 13px;
  white-space: pre-line;
}
.reminder-button {
  width: calc(100% - 36px);
  margin: 0 18px 8px;
}
</style>
