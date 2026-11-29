import { useEffect, useState } from 'react'
import { useParams } from 'react-router'
import Button from '../components/Button.jsx'
import FormField from '../components/FormField.jsx'
import { getCourse, updateCourse } from '../services/courses.js'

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

  const saving = saveStatus === 'saving'

  useEffect(() => {
    let active = true

    getCourse(courseId)
      .then((loaded) => {
        if (!active) return

        setCourse(loaded)
        setLevel(loaded.level ?? '')
      })
      .catch(() => {
        if (active) setLoadError(true)
      })

    return () => {
      active = false
    }
  }, [courseId])

  async function handleSubmit(event) {
    event.preventDefault()

    if (saving) return

    const formElement = event.currentTarget

    setErrors({})
    setMessage('')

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
          ...(removeBanner ? { remove_banner: true } : {}),
        },
        cover,
        banner,
      )

      setCourse(updated)
      setLevel(updated.level ?? '')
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
          <legend>Clasificación y banner del curso</legend>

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
