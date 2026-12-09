<template>
  <div class="project-page bg-[#F6F8FA] min-h-screen pt-[88px] sm:pt-[104px] pb-16">
    <div v-if="loading" class="max-w-[1210px] mx-auto px-4 space-y-6">
      <div class="h-72 bg-gray-200 animate-pulse rounded-2xl"></div>
      <div class="h-40 bg-gray-200 animate-pulse rounded-2xl"></div>
    </div>

    <div v-else-if="!project" class="max-w-xl mx-auto px-4 py-20 text-center">
      <h1 class="text-2xl font-extrabold text-[#0F2A44] mb-2">Project Not Found</h1>
      <p class="text-sm text-gray-500 mb-6">This project is either in draft or no longer available.</p>
      <router-link to="/listings" class="inline-flex items-center px-6 py-3 rounded-xl bg-[#16B4E8] text-[#0F2A44] font-bold text-sm">
        Browse All Properties
      </router-link>
    </div>

    <div v-else class="max-w-[1210px] mx-auto px-4 space-y-8">
      <!-- Breadcrumb -->
      <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-xs text-gray-500">
        <router-link to="/" class="hover:text-[#16B4E8]">Home</router-link>
        <span>/</span>
        <router-link to="/listings" class="hover:text-[#16B4E8]">Listings</router-link>
        <span>/</span>
        <span class="text-[#0F2A44] font-semibold">{{ project.name }}</span>
      </nav>

      <!-- Hero Banner -->
      <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div v-if="project.images?.length" class="h-64 sm:h-96 bg-gray-900 relative overflow-hidden">
          <img
            :src="project.images[0]"
            :alt="project.name"
            width="1200"
            height="480"
            loading="eager"
            class="w-full h-full object-cover"
          />
          <div class="absolute inset-0 bg-gradient-to-t from-black/75 via-black/20 to-transparent"></div>
          <div class="absolute bottom-6 left-6 right-6 text-white">
            <span class="inline-block px-3 py-1 rounded-full bg-[#16B4E8] text-[#0F2A44] text-[11px] font-black uppercase tracking-wider mb-2">
              {{ project.location || 'Islamabad' }}
            </span>
            <h1 class="text-2xl sm:text-4xl font-black tracking-tight">{{ project.name }}</h1>
            <p v-if="project.developer" class="text-xs sm:text-sm text-white/85 mt-1">By {{ project.developer }}</p>
          </div>
        </div>
        <div v-else class="p-8 bg-gradient-to-r from-[#0F2A44] to-[#0B3B66] text-white">
          <span class="inline-block px-3 py-1 rounded-full bg-[#16B4E8] text-[#0F2A44] text-[11px] font-black uppercase tracking-wider mb-2">
            {{ project.location || 'Islamabad' }}
          </span>
          <h1 class="text-2xl sm:text-4xl font-black tracking-tight">{{ project.name }}</h1>
          <p v-if="project.developer" class="text-xs sm:text-sm text-white/85 mt-1">Developer: {{ project.developer }}</p>
        </div>

        <div class="p-6 sm:p-8 space-y-6">
          <div v-if="project.description">
            <h2 class="text-lg font-bold text-[#0F2A44] mb-2">Project Overview</h2>
            <p class="text-sm text-gray-600 leading-relaxed whitespace-pre-line">{{ project.description }}</p>
          </div>

          <div v-if="project.amenities?.length">
            <h2 class="text-lg font-bold text-[#0F2A44] mb-3">Key Amenities & Features</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2.5">
              <div
                v-for="(item, idx) in project.amenities"
                :key="idx"
                class="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-100 text-xs font-semibold text-[#0F2A44]"
              >
                {{ item }}
              </div>
            </div>
          </div>

          <div v-if="project.payment_plan">
            <h2 class="text-lg font-bold text-[#0F2A44] mb-2">Payment Plan</h2>
            <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 text-sm text-gray-700 whitespace-pre-line">
              {{ project.payment_plan }}
            </div>
          </div>

          <div v-if="project.faq?.length">
            <h2 class="text-lg font-bold text-[#0F2A44] mb-3">Frequently Asked Questions</h2>
            <div class="space-y-3">
              <div v-for="(item, idx) in project.faq" :key="idx" class="p-4 rounded-xl bg-slate-50 border border-slate-100">
                <h3 class="text-sm font-bold text-[#0F2A44]">{{ item.q || item.question }}</h3>
                <p class="text-xs text-gray-600 mt-1 leading-relaxed">{{ item.a || item.answer }}</p>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Linked Properties -->
      <section v-if="linkedProperties.length" class="space-y-4">
        <div class="flex items-center justify-between">
          <h2 class="text-xl font-extrabold text-[#0F2A44]">
            Available Units & Plots in {{ project.name }}
          </h2>
          <router-link to="/listings" class="text-xs font-bold text-[#16B4E8] hover:underline">
            View All Listings &rarr;
          </router-link>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          <PropertyCard v-for="prop in linkedProperties" :key="prop.id" :property="prop" />
        </div>
      </section>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, onUnmounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import PropertyCard from '../components/property/PropertyCard.vue'

const route = useRoute()
const loading = ref(true)
const project = ref(null)
const linkedProperties = ref([])

const API_BASE = import.meta.env.VITE_API_URL || '/api'

const updateProjectSEO = (proj) => {
  if (!proj || typeof document === 'undefined') return
  const title = proj.meta_title || `${proj.name} – ${proj.location || 'Islamabad'} | Top Linkers Group`
  const desc = proj.meta_description || (proj.description || `${proj.name} in ${proj.location || 'Islamabad'}. Payment plans, amenities & verified units.`).slice(0, 158)
  const canonicalUrl = `https://toplinkersgroup.com/projects/${encodeURIComponent(proj.slug)}`
  document.title = title

  const metaDesc = document.querySelector('meta[name="description"]')
  if (metaDesc) metaDesc.setAttribute('content', desc)
  const canonical = document.querySelector('link[rel="canonical"]')
  if (canonical) canonical.setAttribute('href', canonicalUrl)

  const existing = document.getElementById('seo-project-jsonld')
  if (existing) existing.remove()
  const script = document.createElement('script')
  script.id = 'seo-project-jsonld'
  script.type = 'application/ld+json'
  script.text = JSON.stringify({
    '@context': 'https://schema.org',
    '@type': 'Residence',
    name: proj.name,
    description: desc,
    url: canonicalUrl,
    address: {
      '@type': 'PostalAddress',
      addressLocality: proj.location || 'Islamabad',
      addressCountry: 'PK'
    }
  })
  document.head.appendChild(script)
}

const loadProject = async (slug) => {
  loading.value = true
  project.value = null
  linkedProperties.value = []
  try {
    const res = await fetch(`${API_BASE}/projects/${encodeURIComponent(slug)}`)
    if (!res.ok) return
    const data = await res.json()
    project.value = data
    linkedProperties.value = (data.properties || []).map((p) => ({
      ...p,
      images: p.image ? [p.image] : [],
      address: p.location || 'Islamabad',
      city: 'Islamabad',
      beds: Number(p.bedrooms || 0),
      baths: Number(p.bathrooms || 0),
      status: p.purpose || 'for-sale'
    }))
    updateProjectSEO(data)
  } catch (e) {
    console.error('Failed to load project', e)
  } finally {
    loading.value = false
  }
}

onMounted(() => loadProject(route.params.slug))
watch(() => route.params.slug, (s) => { if (s) loadProject(s) })
onUnmounted(() => {
  const existing = document.getElementById('seo-project-jsonld')
  if (existing) existing.remove()
})
</script>
