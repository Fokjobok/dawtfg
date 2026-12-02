import { useEffect, useRef, useState } from 'react'

import Button from './Button.jsx'
import FormField from './FormField.jsx'
import { useToasts } from './ToastProvider.jsx'
import { createLesson, getLessons } from '../services/lessons.js'

import styles from './LessonPanel.module.scss'

export default function LessonPanel({ courseId, topicId, unit, onCreated }) {
  const [page, setPage] = useState(1)
  const [retry, setRetry] = useState(0)
  const [result, setResult] = useState(null)

  const queryKey = `${page}:${retry}`
  const current = result?.key === queryKey ? result : null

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

    if (saving.current || !current?.context?.can_create) return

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
    <section className={styles.panel} aria-busy={!current || pending}>
      <h2>Lecciones de {unit.title}</h2>

      {result?.context?.can_create && (
        <form
          className={styles.form}
          onSubmit={handleSubmit}
          aria-label="Crear lección"
          aria-busy={pending}
        >
          <fieldset className={styles.fields} disabled={pending || !current}>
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
          <Button onClick={() => setRetry((value) => value + 1)}>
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

              {lesson.body && <p className={styles.body}>{lesson.body}</p>}

              {lesson.video && (
                <>
                  <iframe
                    className={styles.video}
                    src={lesson.video.embed_url}
                    title={`Vídeo de ${lesson.title}`}
                    loading="lazy"
                    referrerPolicy="strict-origin-when-cross-origin"
                    allow="fullscreen; picture-in-picture"
                    allowFullScreen
                  />

                  <a
                    href={lesson.video.url}
                    target="_blank"
                    rel="noopener noreferrer"
                  >
                    Abrir vídeo en{' '}
                    {lesson.video.provider === 'youtube' ? 'YouTube' : 'Vimeo'}
                  </a>
                </>
              )}
            </article>
          ))}

          {current.meta.last_page > 1 && (
            <nav
              className={styles.actions}
              aria-label="Paginación de lecciones"
            >
              <Button
                disabled={page <= 1}
                onClick={() => setPage((value) => value - 1)}
              >
                Anterior
              </Button>

              <span>
                {page} / {current.meta.last_page}
              </span>

              <Button
                disabled={page >= current.meta.last_page}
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
