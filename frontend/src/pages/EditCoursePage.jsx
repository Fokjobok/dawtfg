import { useEffect, useState } from 'react'
import { useParams } from 'react-router'
import Button from '../components/Button.jsx'
import FormField from '../components/FormField.jsx'
import { getCourse, updateCourse } from '../services/courses.js'
import { getSpecialtyCoaches } from '../services/specialities.js'

export default function EditCoursePage() {
  const { courseId } = useParams()

  return <CourseLevelEditor key={courseId} courseId={courseId} />
}

function CourseLevelEditor({ courseId }) {
  const [course, setCourse] = useState(null)
  const [level, setLevel] = useState('')

  const [cover, setCover] = useState(null)
  const [banner, setBanner] = useState(null)
  const [removeBanner, setRemoveBanner] = useState(false)

  const [loadError, setLoadError] = useState(false)
  const [saveStatus, setSaveStatus] = useState('idle')
  const [errors, setErrors] = useState({})
  const [message, setMessage] = useState('')

  const [additionalCoachIds, setAdditionalCoachIds] = useState([])
  const [coaches, setCoaches] = useState([])
  const [coachesStatus, setCoachesStatus] = useState('idle')
  const [coachesRetry, setCoachesRetry] = useState(0)

  const saving = saveStatus === 'saving'

  useEffect(() => {
    let active = true

    getCourse(courseId)
      .then((loaded) => {
        if (!active) return

        setCourse(loaded)
        setLevel(loaded.level ?? '')

        setAdditionalCoachIds(
          loaded.additional_coaches.map((coach) => Number(coach.id)),
        )
        setCoachesStatus(loaded.specialty_id ? 'loading' : 'idle')
      })
      .catch(() => {
        if (active) setLoadError(true)
      })

    return () => {
      active = false
    }
  }, [courseId])

  const specialtyId = course?.specialty_id

  useEffect(() => {
    if (!specialtyId) return

    let active = true

    async function loadCoaches() {
      try {
        const items = []
        let page = 1
        let lastPage = 1

        do {
          const response = await getSpecialtyCoaches(specialtyId, page)

          if (!active) return

          items.push(...response.data)
          lastPage = response.meta.last_page
          page += 1
        } while (page <= lastPage)

        setCoaches(items)
        setCoachesStatus('ready')
      } catch {
        if (active) setCoachesStatus('error')
      }
    }

    loadCoaches()

    return () => {
      active = false
    }
  }, [specialtyId, coachesRetry])

  const originalCoachIds = (course?.additional_coaches ?? []).map((coach) =>
    Number(coach.id),
  )

  const collaboratorsChanged =
    additionalCoachIds.length !== originalCoachIds.length ||
    additionalCoachIds.some((id) => !originalCoachIds.includes(id))

  const availableCoachIds = new Set(coaches.map((coach) => Number(coach.id)))

  const coachOptions = Array.from(
    new Map(
      [...(course?.additional_coaches ?? []), ...coaches].map((coach) => [
        Number(coach.id),
        coach,
      ]),
    ).values(),
  ).filter((coach) => Number(coach.id) !== Number(course?.coach_id))

  const collaboratorErrors = Object.entries(errors)
    .filter(
      ([field]) =>
        field === 'additional_coach_ids' ||
        field.startsWith('additional_coach_ids.'),
    )
    .flatMap(([, messages]) => messages)

  function handleCollaboratorsChange(event) {
    const ids = Array.from(event.target.selectedOptions, (option) =>
      Number(option.value),
    )

    if (ids.length > 3 && ids.length > additionalCoachIds.length) {
      setErrors((current) => ({
        ...current,
        additional_coach_ids: [
          'Puedes seleccionar un máximo de tres colaboradores.',
        ],
      }))
      return
    }

    setAdditionalCoachIds(ids)

    setErrors((current) =>
      Object.fromEntries(
        Object.entries(current).filter(
          ([field]) =>
            field !== 'additional_coach_ids' &&
            !field.startsWith('additional_coach_ids.'),
        ),
      ),
    )
  }

  async function handleSubmit(event) {
    event.preventDefault()

    if (saving) return

    const formElement = event.currentTarget

    setErrors({})
    setMessage('')

    if (additionalCoachIds.length > 3) {
      setErrors({
        additional_coach_ids: [
          'Reduce la selección a un máximo de tres colaboradores.',
        ],
      })
      setMessage('Revisa el equipo docente.')
      setSaveStatus('error')
      return
    }

    const fileErrors = {}

    if (cover && cover.size > 2 * 1024 * 1024) {
      fileErrors.cover = ['La portada no puede superar los 2 MB.']
    }

    if (banner && banner.size > 2 * 1024 * 1024) {
      fileErrors.banner = ['El banner no puede superar los 2 MB.']
    }

    if (Object.keys(fileErrors).length > 0) {
      setErrors(fileErrors)
      setMessage('Revisa las imágenes del curso.')
      setSaveStatus('error')
      return
    }

    setSaveStatus('saving')

    try {
      const updated = await updateCourse(
        courseId,
        {
          level,
          ...(collaboratorsChanged
            ? { additional_coach_ids: additionalCoachIds }
            : {}),
          ...(removeBanner ? { remove_banner: true } : {}),
        },
        cover,
        banner,
      )

      setCourse(updated)
      setLevel(updated.level ?? '')
      setAdditionalCoachIds(
        updated.additional_coaches.map((coach) => Number(coach.id)),
      )
      setCover(null)
      setBanner(null)
      setRemoveBanner(false)

      for (const field of ['cover', 'banner']) {
        const input = formElement.elements.namedItem(field)
        if (input) input.value = ''
      }

      setMessage('Curso actualizado.')
      setSaveStatus('success')
    } catch (error) {
      setErrors(error.errors ?? {})
      setMessage(
        error.status === 422
          ? 'Revisa los datos del curso.'
          : 'No se pudo guardar. Recarga la página e inténtalo de nuevo.',
      )
      setSaveStatus('error')
    }
  }

  if (loadError) {
    return (
      <p role="alert">
        No se pudo abrir el curso o no tienes permiso para editarlo.
      </p>
    )
  }

  if (!course) {
    return <p role="status">Cargando curso…</p>
  }

  return (
    <section aria-labelledby="edit-course-title">
      <h1 id="edit-course-title">Editar curso</h1>
      <p>{course.title}</p>

      <form onSubmit={handleSubmit} aria-busy={saving}>
        <fieldset disabled={saving}>
          <legend>Equipo docente, clasificación e imágenes</legend>

          <p>Responsable: {course.coach?.name ?? 'Sin asignar'}</p>

          <FormField
            as="select"
            id="edit-course-collaborators"
            label="Coaches colaboradores"
            multiple
            value={additionalCoachIds.map(String)}
            onChange={handleCollaboratorsChange}
            errors={collaboratorErrors}
            disabled={coachesStatus !== 'ready'}
            hint="Opcional. Máximo tres. Mantén Ctrl para seleccionar o desmarcar varios."
          >
            {coachOptions.map((coach) => {
              const id = Number(coach.id)
              const available = availableCoachIds.has(id)
              const selected = additionalCoachIds.includes(id)

              return (
                <option
                  key={id}
                  value={String(id)}
                  disabled={!available && !selected}
                >
                  {coach.name}
                  {!available ? ' (revisar asignación)' : ''}
                </option>
              )
            })}
          </FormField>

          {coachesStatus === 'loading' && (
            <p role="status">Cargando Coaches de la especialidad…</p>
          )}

          {coachesStatus === 'error' && (
            <div>
              <p role="alert">No se pudieron cargar los Coaches disponibles.</p>

              <Button
                variant="secondary"
                onClick={() => {
                  setCoachesStatus('loading')
                  setCoachesRetry((value) => value + 1)
                }}
              >
                Reintentar
              </Button>
            </div>
          )}

          {!course.specialty_id && (
            <p>
              El curso necesita una especialidad para seleccionar colaboradores.
            </p>
          )}

          <FormField
            as="select"
            id="edit-course-level"
            name="level"
            label="Nivel del curso"
            value={level}
            onChange={(event) => setLevel(event.target.value)}
            errors={errors.level}
            required
          >
            <option value="">Selecciona un nivel</option>
            <option value="beginner">Principiante</option>
            <option value="advanced">Avanzado</option>
            <option value="expert">Experto</option>
          </FormField>

          <FormField
            id="edit-course-cover"
            name="cover"
            label="Portada del catálogo"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            onChange={(event) => setCover(event.target.files?.[0] ?? null)}
            errors={errors.cover}
            hint="Imagen exterior. Recomendada en proporción 2:1. JPG, PNG o WebP; máximo 2 MB y 4096 × 2048 píxeles."
          />

          {course.banner_url && (
            <FormField
              as="select"
              id="edit-banner-action"
              label="Banner actual"
              value={removeBanner ? 'remove' : 'keep'}
              onChange={(event) => {
                const removing = event.target.value === 'remove'
                setRemoveBanner(removing)

                if (removing) {
                  setBanner(null)

                  const input =
                    event.currentTarget.form.elements.namedItem('banner')
                  if (input) input.value = ''
                }
              }}
              errors={errors.remove_banner}
            >
              <option value="keep">Conservar el actual</option>
              <option value="remove">Retirar el banner</option>
            </FormField>
          )}

          <FormField
            key={course.banner_url ?? 'no-banner'}
            id="edit-course-banner"
            name="banner"
            label={course.banner_url ? 'Sustituir banner' : 'Añadir banner'}
            type="file"
            accept="image/jpeg,image/png,image/webp"
            onChange={(event) => {
              setBanner(event.target.files?.[0] ?? null)
              setRemoveBanner(false)
            }}
            errors={errors.banner}
            hint="Opcional. Proporción 21:9, por ejemplo 2100 × 900. JPG, PNG o WebP; máximo 2 MB y 4096 × 2048 píxeles."
          />

          {message && (
            <p role={saveStatus === 'error' ? 'alert' : 'status'}>{message}</p>
          )}

          <Button type="submit" disabled={saving}>
            {saving ? 'Guardando…' : 'Guardar cambios'}
          </Button>
        </fieldset>
      </form>
    </section>
  )
}
