import { apiRequest } from './api.js'
import { prepareCsrf } from './auth.js'

export async function createCourse(details, cover = null, banner = null) {
  const payload = new FormData()

  const fields = [
    'title',
    'description',
    'specialty_id',
    'coach_id',
    'price',
    'status',
    'level',
  ]

  for (const field of fields) {
    if (details[field] !== undefined && details[field] !== '') {
      payload.append(field, String(details[field]))
    }
  }

  for (const id of details.additional_coach_ids ?? []) {
    payload.append('additional_coach_ids[]', String(id))
  }

  if (cover) {
    payload.append('cover', cover)
  }

  if (banner) {
    payload.append('banner', banner)
  }

  await prepareCsrf()

  const response = await apiRequest('/courses', {
    method: 'POST',
    body: payload,
    signal: AbortSignal.timeout(30000),
  })

  return response.data
}

export async function getCourses(page = 1, filters = {}) {
  const params = new URLSearchParams({
    page: String(page),
    per_page: '12',
  })

  if (filters.level) {
    params.set('filter[level]', filters.level)
  }

  if (filters.specialty_id) {
    params.set('filter[specialty_id]', String(filters.specialty_id))
  }

  if (filters.category_id) {
    params.set('filter[category_id]', String(filters.category_id))
  }

  return apiRequest(`/courses?${params}`)
}

export async function getCourse(courseId) {
  const response = await apiRequest(`/courses/${encodeURIComponent(courseId)}`)

  return response.data
}

export async function updateCourse(
  courseId,
  details,
  cover = null,
  banner = null,
) {
  const hasFiles = Boolean(cover || banner)
  let body = details

  if (hasFiles) {
    body = new FormData()
    body.append('_method', 'PATCH')

    if (cover) body.append('cover', cover)
    if (banner) body.append('banner', banner)

    for (const [field, value] of Object.entries(details)) {
      if (value === undefined) continue

      const serialized = Array.isArray(value)
        ? JSON.stringify(value)
        : typeof value === 'boolean'
          ? String(Number(value))
          : String(value ?? '')

      body.append(field, serialized)
    }
  }

  await prepareCsrf()

  const response = await apiRequest(
    `/courses/${encodeURIComponent(courseId)}`,
    {
      method: hasFiles ? 'POST' : 'PATCH',
      body,
      signal: AbortSignal.timeout(30000),
    },
  )

  return response.data
}

export async function getManagedCourses(page = 1) {
  return apiRequest(`/teaching/courses?page=${page}&per_page=12`)
}

export async function deleteCourse(courseId) {
  await prepareCsrf()

  return apiRequest(`/courses/${encodeURIComponent(courseId)}`, {
    method: 'DELETE',
  })
}

export async function getPublicCourse(courseId) {
  const response = await apiRequest(
    `/catalog/courses/${encodeURIComponent(courseId)}`,
  )

  return response.data
}
