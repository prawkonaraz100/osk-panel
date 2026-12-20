<script setup lang="ts">
import { officeContextChanged } from './modules/ResourcesCore/api'
import LearnerBookingWorkspace from './modules/CalendarTraining/LearnerBookingWorkspace.vue'
import CalendarWorkspace from './modules/CalendarTraining/CalendarWorkspace.vue'
import DashboardWorkspace from './modules/CommerceDashboard/DashboardWorkspace.vue'
import PurchaseHistoryWorkspace from './modules/CommerceDashboard/PurchaseHistoryWorkspace.vue'
import OrganizationExpensesWorkspace from './modules/OrganizationExpenses/OrganizationExpensesWorkspace.vue'
import OrganizationFinancialReportsWorkspace from './modules/OrganizationFinancialReports/OrganizationFinancialReportsWorkspace.vue'
import OwnerCockpitWorkspace from './modules/OwnerCockpit/OwnerCockpitWorkspace.vue'
import AuthWorkspace from './modules/IdentityTenant/AuthWorkspace.vue'
import RegistrationWorkspace from './modules/IdentityTenant/RegistrationWorkspace.vue'
import InternalExamPurchaseWorkspace from './modules/InternalExams/InternalExamPurchaseWorkspace.vue'
import InternalExamWorkspace from './modules/InternalExams/InternalExamWorkspace.vue'
import LearningAccessWorkspace from './modules/LearningAccess/LearningAccessWorkspace.vue'
import LicensePurchaseWorkspace from './modules/LearningAccess/LicensePurchaseWorkspace.vue'
import SettingsWorkspace from './modules/OrganizationSettings/SettingsWorkspace.vue'
import ResourceWorkspace from './modules/ResourcesCore/ResourceWorkspace.vue'
import StudentCourseWorkspace from './modules/StudentsCourses/StudentCourseWorkspace.vue'

import SalesCrmWorkspace from './modules/SalesCrm/SalesCrmWorkspace.vue'
import WorkTimeWorkspace from './modules/WorkTime/WorkTimeWorkspace.vue'

const isSalesRoute = window.location.pathname === '/sprzedaz'
const isAuthRoute = ['/login', '/forgot-password', '/reset-password'].includes(window.location.pathname)
const isRegistrationRoute = window.location.pathname === '/register'
const isDashboardRoute = window.location.pathname === '/'
const isPurchaseHistoryRoute = window.location.pathname === '/historia-zakupow'
const isOrganizationExpensesRoute = window.location.pathname === '/wydatki'
const isOrganizationFinancialReportsRoute = window.location.pathname === '/raporty-finansowe'
const isOwnerCockpitRoute = window.location.pathname === '/raporty/wlasciciela'
const isLearnerRoute = window.location.pathname === '/moje-jazdy'
const isCalendarRoute = window.location.pathname === '/kalendarz'
const isStudentCourseRoute = window.location.pathname === '/kursanci'
  || window.location.pathname.startsWith('/kursanci/')
const isLicensePurchaseRoute = window.location.pathname === '/licencje/wykup'
const isLearningAccessRoute = window.location.pathname === '/licencje/panel'
const isInternalExamPurchaseRoute = window.location.pathname === '/egzamin-wewnetrzny/wykup'
const isInternalExamRoute = window.location.pathname === '/egzamin-wewnetrzny/panel'
const isSettingsRoute = window.location.pathname === '/ustawienia'
const isWorkTimeRoute = window.location.pathname === '/czas-pracy'
</script>

<template>
  <RegistrationWorkspace v-if="isRegistrationRoute" />
  <AuthWorkspace v-else-if="isAuthRoute" />
  <LearnerBookingWorkspace v-else-if="isLearnerRoute" />
  <main
    v-else-if="officeContextChanged"
    class="workspace"
  >
    <section class="table-card">
      <h1>Zmieniła się szkoła lub dostęp</h1>
      <p role="alert">
        Ukryliśmy poprzednie dane. Sprawdź aktywną szkołę i uprawnienia przed ponowieniem operacji.
      </p>
      <a
        class="button primary"
        href="/"
      >
        Przejdź do panelu głównego
      </a>
    </section>
  </main>
  <DashboardWorkspace v-else-if="isDashboardRoute" />
  <SalesCrmWorkspace v-else-if="isSalesRoute" />
  <PurchaseHistoryWorkspace v-else-if="isPurchaseHistoryRoute" />
  <OrganizationExpensesWorkspace v-else-if="isOrganizationExpensesRoute" />
  <OrganizationFinancialReportsWorkspace v-else-if="isOrganizationFinancialReportsRoute" />
  <OwnerCockpitWorkspace v-else-if="isOwnerCockpitRoute" />
  <CalendarWorkspace v-else-if="isCalendarRoute" />
  <InternalExamPurchaseWorkspace v-else-if="isInternalExamPurchaseRoute" />
  <InternalExamWorkspace v-else-if="isInternalExamRoute" />
  <LicensePurchaseWorkspace v-else-if="isLicensePurchaseRoute" />
  <LearningAccessWorkspace v-else-if="isLearningAccessRoute" />
  <SettingsWorkspace v-else-if="isSettingsRoute" />
  <WorkTimeWorkspace v-else-if="isWorkTimeRoute" />
  <StudentCourseWorkspace v-else-if="isStudentCourseRoute" />
  <ResourceWorkspace v-else />
</template>
