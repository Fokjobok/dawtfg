import { apiRequest } from './api.js'
import { prepareCsrf } from './auth.js'

export function getLessons(courseId, topicId, unitId, page = 1) {
  const course = encodeURIComponent(courseId)
  const topic = encodeURIComponent(topicId)
  const unit = encodeURIComponent(unitId)

  return apiRequest(
    `/courses/${course}/topics/${topic}/units/${unit}/lessons?page=${page}&per_page=20`,
  )
}

export async function createLesson(courseId, topicId, unitId, details) {
  const course = encodeURIComponent(courseId)
  const topic = encodeURIComponent(topicId)
  const unit = encodeURIComponent(unitId)

  await prepareCsrf()

  const response = await apiRequest(
    `/courses/${course}/topics/${topic}/units/${unit}/lessons`,
    {
      method: 'POST',
      body: details,
    },
  )

  return response.data
}
