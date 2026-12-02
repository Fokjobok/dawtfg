import { apiRequest } from './api.js'
import { prepareCsrf } from './auth.js'

export const OUTLINE_PAGE_SIZE = 20

function coursePath(courseId) {
  return `/courses/${encodeURIComponent(courseId)}`
}

function unitsPath(courseId, topicId) {
  return `${coursePath(courseId)}/topics/${encodeURIComponent(topicId)}/units`
}

export async function getClassroom(courseId) {
  const response = await apiRequest(`${coursePath(courseId)}/classroom`)
  return response.data
}

export function getCourseTopics(courseId, page = 1) {
  return apiRequest(
    `${coursePath(courseId)}/topics?page=${page}&per_page=${OUTLINE_PAGE_SIZE}`,
  )
}

export function getCourseUnits(courseId, topicId, page = 1) {
  return apiRequest(
    `${unitsPath(courseId, topicId)}?page=${page}&per_page=${OUTLINE_PAGE_SIZE}`,
  )
}

export async function createCourseTopic(courseId, title) {
  await prepareCsrf()

  const response = await apiRequest(`${coursePath(courseId)}/topics`, {
    method: 'POST',
    body: { title },
  })

  return response.data
}

export async function createCourseUnit(courseId, topicId, title) {
  await prepareCsrf()

  const response = await apiRequest(unitsPath(courseId, topicId), {
    method: 'POST',
    body: { title },
  })

  return response.data
}

export async function deleteCourseTopic(courseId, topicId) {
  await prepareCsrf()

  return apiRequest(
    `${coursePath(courseId)}/topics/${encodeURIComponent(topicId)}`,
    { method: 'DELETE' },
  )
}

export async function deleteCourseUnit(courseId, topicId, unitId) {
  await prepareCsrf()

  return apiRequest(
    `${unitsPath(courseId, topicId)}/${encodeURIComponent(unitId)}`,
    { method: 'DELETE' },
  )
}

export async function updateCourseTopic(courseId, topicId, changes) {
  await prepareCsrf()

  const response = await apiRequest(
    `${coursePath(courseId)}/topics/${encodeURIComponent(topicId)}`,
    {
      method: 'PATCH',
      body: changes,
    },
  )

  return response.data
}

export async function updateCourseUnit(courseId, topicId, unitId, changes) {
  await prepareCsrf()

  const response = await apiRequest(
    `${unitsPath(courseId, topicId)}/${encodeURIComponent(unitId)}`,
    {
      method: 'PATCH',
      body: changes,
    },
  )

  return response.data
}
