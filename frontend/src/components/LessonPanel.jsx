import { useEffect, useRef, useState } from 'react'

import Button from './Button.jsx'
import FormField from './FormField.jsx'
import LessonActions from './LessonActions.jsx'
import { useToasts } from './ToastProvider.jsx'
import { createLesson, getLessons } from '../services/lessons.js'

import styles from './LessonPanel.module.scss'
import LessonContent from './LessonContent.jsx'

export default function LessonPanel({ courseId, topicId, unit, onCreated }) {
  const [page, setPage] = useState(1)
  const [retry, setRetry] = useState(0)
  const [result, setResult] = useState(null)

  const queryKey = `${page}:${retry}`
  const current = result?.key === queryKey ? result : null
  const [activeLessonId, setActiveLessonId] = useState(null)

  useEffect(() => {
    mounted.current = true

    return () => {
      mounted.current = false
    }
  }, [])

  const { notify } = useToasts()

  const [form, setForm] = useState({
    title: '',
    body: '',
    video_url: '',
  })
  const [errors, setErrors] = useState({})
  const [pending, setPending] = useState(false)

  const saving = useRef(false)
  const mounted = useRef(false)
  const panelRef = useRef(null)

  const locked = pending || activeLessonId !== null

  function handleLessonChanged() {
    setActiveLessonId(null)
    setRetry((value) => value + 1)
    onCreated?.()
    panelRef.current?.focus({ preventScroll: true })
  }

  useEffect(() => {
    let active = true

    getLessons(courseId, topicId, unit.id, page)
      .then((response) => {
        if (!active) return

        if (page > response.meta.last_page) {
          setPage(response.meta.last_page)
          return
        }

        setResult({ ...response, key: queryKey })
      })
      .catch((error) => {
        if (active) setResult({ error, key: queryKey })
      })

    return () => {
      active = false
    }
  }, [courseId, topicId, unit.id, page, queryKey])

  function handleChange(event) {
    const { name, value } = event.target

    setForm((currentForm) => ({
      ...currentForm,
      [name]: value,
    }))
  }

  async function handleSubmit(event) {
    event.preventDefault()

    if (
      saving.current ||
      activeLessonId !== null ||
      !current?.context?.can_create
    ) {
      return
    }

    saving.current = true
    setPending(true)
    setErrors({})

    try {
      const created = await createLesson(courseId, topicId, unit.id, {
        title: form.title.trim(),
        body: form.body.trim() || null,
        video_url: form.video_url.trim() || null,
      })

      onCreated?.()

      if (!mounted.current) return

      setForm({ title: '', body: '', video_url: '' })
      setPage(Math.ceil(created.position / 20))
      setRetry((value) => value + 1)

      notify('success', 'Lección creada correctamente.')
    } catch (error) {
      if (!mounted.current) return

      setErrors(error.errors || {})

      if ([401, 403, 404].includes(error.status)) {
        setRetry((value) => value + 1)
      }

      notify(
        'error',
        error.status === 422
          ? 'Revisa los campos de la lección.'
          : 'No se pudo crear la lección. Comprueba tu sesión.',
      )
    } finally {
      saving.current = false

      if (mounted.current) setPending(false)
    }
  }

  return (
    <section
      className={styles.panel}
      aria-busy={!current || pending}
      ref={panelRef}
      tabIndex={-1}
    >
      <h2>Lecciones de {unit.title}</h2>

      {result?.context?.can_create && (
        <form
          className={styles.form}
          onSubmit={handleSubmit}
          aria-label="Crear lección"
          aria-busy={pending}
        >
          <fieldset className={styles.fields} disabled={locked || !current}>
            <legend>Nueva lección</legend>

            <p>
              Añade texto, un vídeo o ambos. La lección será visible para
              quienes tengan acceso al aula.
            </p>

            <FormField
              id="lesson-title"
              name="title"
              label="Título"
              required
              maxLength={150}
              value={form.title}
              onChange={handleChange}
              errors={errors.title}
            />

            <FormField
              as="textarea"
              id="lesson-body"
              name="body"
              label="Texto"
              rows={6}
              maxLength={30000}
              value={form.body}
              onChange={handleChange}
              errors={errors.body}
            />

            <FormField
              id="lesson-video"
              name="video_url"
              label="Enlace del vídeo"
              type="url"
              maxLength={2048}
              hint="Enlace HTTPS de YouTube o Vimeo."
              value={form.video_url}
              onChange={handleChange}
              errors={errors.video_url}
            />

            {errors.content?.length > 0 && (
              <p role="alert">{errors.content.join(' ')}</p>
            )}

            <Button
              type="submit"
              disabled={
                !form.title.trim() ||
                (!form.body.trim() && !form.video_url.trim())
              }
            >
              {pending ? 'Guardando…' : 'Crear lección'}
            </Button>
          </fieldset>
        </form>
      )}

      {!current && <p role="status">Cargando lecciones…</p>}

      {current?.error && (
        <>
          <p role="alert">No se pudieron consultar las lecciones.</p>
          <Button
            disabled={locked}
            onClick={() => setRetry((value) => value + 1)}
          >
            Reintentar
          </Button>
        </>
      )}

      {current?.data && (
        <>
          {current.data.length === 0 && (
            <p>Este apartado todavía no tiene lecciones.</p>
          )}

          {current.data.map((lesson) => (
            <article key={lesson.id} className={styles.lesson}>
              <h3>
                {lesson.position}. {lesson.title}
              </h3>

              {lesson.author && <p>Por {lesson.author.name}</p>}

              <LessonContent title={lesson.title} blocks={lesson.blocks} />
              {(lesson.can_edit || lesson.can_delete) && (
                <LessonActions
                  courseId={courseId}
                  topicId={topicId}
                  unitId={unit.id}
                  lesson={lesson}
                  disabled={
                    pending ||
                    (activeLessonId !== null && activeLessonId !== lesson.id)
                  }
                  onLockChange={(active) => {
                    setActiveLessonId(active ? lesson.id : null)
                  }}
                  onChanged={handleLessonChanged}
                />
              )}
            </article>
          ))}

          {current.meta.last_page > 1 && (
            <nav
              className={styles.actions}
              aria-label="Paginación de lecciones"
            >
              <Button
                disabled={locked || page <= 1}
                onClick={() => setPage((value) => value - 1)}
              >
                Anterior
              </Button>

              <span>
                {page} / {current.meta.last_page}
              </span>

              <Button
                disabled={locked || page >= current.meta.last_page}
                onClick={() => setPage((value) => value + 1)}
              >
                Siguiente
              </Button>
            </nav>
          )}
        </>
      )}
    </section>
  )
}
