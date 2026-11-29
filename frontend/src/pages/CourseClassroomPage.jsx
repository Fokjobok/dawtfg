import { useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router'

import Button from '../components/Button.jsx'
import FormField from '../components/FormField.jsx'
import { useToasts } from '../components/ToastProvider.jsx'
import NotFoundPage from './NotFoundPage.jsx'

import {
  OUTLINE_PAGE_SIZE,
  createCourseTopic,
  createCourseUnit,
  getClassroom,
  getCourseTopics,
  getCourseUnits,
  deleteCourseTopic,
  deleteCourseUnit,
} from '../services/courseOutline.js'

import styles from './CourseClassroomPage.module.scss'

export default function CourseClassroomPage() {
  const { courseId } = useParams()

  return <Classroom key={courseId} courseId={courseId} />
}

function Classroom({ courseId }) {
  const [result, setResult] = useState(null)
  const [retry, setRetry] = useState(0)
  const [topic, setTopic] = useState(null)
  const [outlineRevision, setOutlineRevision] = useState(0)

  useEffect(() => {
    let active = true

    getClassroom(courseId)
      .then((data) => {
        if (active) setResult({ data })
      })
      .catch((error) => {
        if (active) setResult({ error })
      })

    return () => {
      active = false
    }
  }, [courseId, retry])

  if (!result) {
    return <p role="status">Cargando curso…</p>
  }

  if ([403, 404].includes(result.error?.status)) {
    return <NotFoundPage />
  }

  if (result.error) {
    return (
      <section className={styles.page}>
        <p role="alert">No se pudo cargar el curso.</p>

        <Button
          onClick={() => {
            setResult(null)
            setRetry((current) => current + 1)
          }}
        >
          Reintentar
        </Button>

        <Link to="/account">Mi cuenta</Link>
      </section>
    )
  }

  const classroom = result.data

  return (
    <section className={styles.page}>
      <Link to="/courses">Volver a cursos</Link>

      <header className={styles.header}>
        <p>Curso #{classroom.id}</p>
        <h1>{classroom.title}</h1>

        {classroom.status === 'draft' && <p>Borrador</p>}
      </header>

      <div className={styles.outline}>
        <OutlinePanel
          courseId={courseId}
          canManage={classroom.can_manage}
          canDelete={classroom.can_delete_outline}
          revision={outlineRevision}
          selectedId={topic?.id}
          onSelect={setTopic}
          onRemoved={(id) => {
            setTopic((current) => (current?.id === id ? null : current))
          }}
        />

        {topic ? (
          <OutlinePanel
            key={topic.id}
            courseId={courseId}
            topic={topic}
            canManage={classroom.can_manage}
            canDelete={classroom.can_delete_outline}
            onChanged={() => setOutlineRevision((value) => value + 1)}
          />
        ) : (
          <section className={styles.panel}>
            <h2>Apartados</h2>
            <p>Selecciona una unidad para consultar sus apartados.</p>
          </section>
        )}
      </div>
    </section>
  )
}

function OutlinePanel({
  courseId,
  topic = null,
  canManage,
  canDelete = false,
  revision = 0,
  selectedId,
  onSelect,
  onChanged,
  onRemoved,
}) {
  const { notify } = useToasts()

  const [page, setPage] = useState(1)
  const [reload, setReload] = useState(0)
  const [result, setResult] = useState(null)
  const [title, setTitle] = useState('')
  const [pending, setPending] = useState(false)
  const [errors, setErrors] = useState({})
  const [deletingId, setDeletingId] = useState(null)

  const alive = useRef(false)
  const saving = useRef(false)
  const panelRef = useRef(null)

  const topicId = topic?.id
  const panelId = topicId ? 'units-panel' : 'topics-panel'
  const queryKey = `${page}:${reload}:${revision}`
  const current = result?.key === queryKey ? result : null

  useEffect(() => {
    let active = true
    alive.current = true

    const request = topicId
      ? getCourseUnits(courseId, topicId, page)
      : getCourseTopics(courseId, page)

    request
      .then((response) => {
        if (!active) return

        if (page > response.meta.last_page) {
          setPage(Math.max(1, response.meta.last_page))
          return
        }

        setResult({
          key: queryKey,
          data: response.data,
          meta: response.meta,
        })
      })
      .catch((error) => {
        if (active) setResult({ key: queryKey, error })
      })

    return () => {
      active = false
      alive.current = false
    }
  }, [courseId, topicId, page, queryKey])

  async function handleCreate(event) {
    event.preventDefault()

    if (!canManage || saving.current || !title.trim()) return

    saving.current = true
    setPending(true)
    setErrors({})

    try {
      const created = topicId
        ? await createCourseUnit(courseId, topicId, title.trim())
        : await createCourseTopic(courseId, title.trim())

      if (!alive.current) return

      setTitle('')
      setPage(Math.ceil(created.position / OUTLINE_PAGE_SIZE))
      setReload((value) => value + 1)
      onSelect?.(created)
      onChanged?.()

      notify('success', topicId ? 'Apartado creado.' : 'Unidad creada.')
    } catch (error) {
      if (!alive.current) return

      setErrors(error.errors ?? {})
      notify(
        'error',
        error.status === 422
          ? 'Revisa el nombre introducido.'
          : 'No se pudo guardar. Comprueba tu sesión e inténtalo de nuevo.',
      )
    } finally {
      saving.current = false
      if (alive.current) setPending(false)
    }
  }

  async function handleDelete(item) {
    if (!canDelete || saving.current || (!topicId && item.units_count > 0)) {
      return
    }

    const label = topicId ? 'el apartado' : 'la unidad'

    if (
      !window.confirm(
        `¿Borrar ${label} «${item.title}»? Esta acción no se puede deshacer.`,
      )
    ) {
      return
    }

    saving.current = true
    setPending(true)
    setDeletingId(item.id)

    try {
      if (topicId) {
        await deleteCourseUnit(courseId, topicId, item.id)
      } else {
        await deleteCourseTopic(courseId, item.id)
      }

      if (!alive.current) return

      setReload((value) => value + 1)
      onRemoved?.(item.id)
      onChanged?.()
      panelRef.current?.focus({ preventScroll: true })

      notify('success', topicId ? 'Apartado eliminado.' : 'Unidad eliminada.')
    } catch (error) {
      if (!alive.current) return

      if ([404, 409].includes(error.status)) {
        setReload((value) => value + 1)
        onChanged?.()
        panelRef.current?.focus({ preventScroll: true })
      }

      if (error.status === 404) {
        onRemoved?.(item.id)
      }

      notify(
        [404, 409].includes(error.status) ? 'warning' : 'error',
        error.status === 409
          ? 'Primero debes vaciar el contenedor antes de borrarlo.'
          : error.status === 404
            ? 'El elemento ya no está disponible.'
            : 'No se pudo borrar. Comprueba tu sesión e inténtalo de nuevo.',
      )
    } finally {
      saving.current = false

      if (alive.current) {
        setPending(false)
        setDeletingId(null)
      }
    }
  }

  return (
    <section
      className={styles.panel}
      aria-labelledby={`${panelId}-title`}
      aria-busy={!current || pending}
    >
      <h2 id={`${panelId}-title`}>
        {topic ? `Apartados de ${topic.title}` : 'Unidades'}
      </h2>

      {!current && <p role="status">Cargando temario…</p>}

      {current?.error && (
        <>
          <p role="alert">No se pudo consultar el temario.</p>
          <Button
            variant="secondary"
            disabled={pending}
            onClick={() => setReload((value) => value + 1)}
          >
            Reintentar
          </Button>
        </>
      )}

      {current?.data && (
        <>
          {current.data.length === 0 ? (
            <p>
              {topic
                ? 'Esta unidad todavía no tiene apartados.'
                : 'Todavía no hay unidades.'}
            </p>
          ) : (
            <ul className={styles.items}>
              {current.data.map((item) => (
                <li key={item.id} className={styles.outlineItem}>
                  {onSelect ? (
                    <Button
                      className={styles.itemButton}
                      variant={selectedId === item.id ? 'primary' : 'secondary'}
                      aria-pressed={selectedId === item.id}
                      disabled={pending}
                      onClick={() => onSelect(item)}
                    >
                      {item.position}. {item.title}
                    </Button>
                  ) : (
                    <span className={styles.unitItem}>
                      {item.position}. {item.title}
                    </span>
                  )}

                  {canDelete && (
                    <Button
                      className={styles.removeButton}
                      variant="secondary"
                      disabled={pending || (!topicId && item.units_count > 0)}
                      onClick={() => handleDelete(item)}
                      aria-label={`Borrar ${
                        topicId ? 'el apartado' : 'la unidad'
                      } ${item.title}`}
                    >
                      {deletingId === item.id ? 'Borrando…' : 'Borrar'}
                    </Button>
                  )}

                  {canDelete && !topicId && item.units_count > 0 && (
                    <small className={styles.itemHint}>
                      Tiene {item.units_count}{' '}
                      {item.units_count === 1 ? 'apartado' : 'apartados'}. Vacía
                      la unidad para borrarla.
                    </small>
                  )}
                </li>
              ))}
            </ul>
          )}

          {current.meta.last_page > 1 && (
            <nav
              className={styles.actions}
              aria-label={
                topic ? 'Paginación de unidades' : 'Paginación de temas'
              }
            >
              <Button
                variant="secondary"
                disabled={pending || page <= 1}
                onClick={() => setPage((value) => value - 1)}
              >
                Anterior
              </Button>

              <span>
                {page} / {current.meta.last_page}
              </span>

              <Button
                variant="secondary"
                disabled={pending || page >= current.meta.last_page}
                onClick={() => setPage((value) => value + 1)}
              >
                Siguiente
              </Button>
            </nav>
          )}
        </>
      )}

      {canManage && (
        <form className={styles.form} onSubmit={handleCreate}>
          <FormField
            id={`${panelId}-name`}
            label={topic ? 'Nombre del apartado' : 'Nombre de la unidad'}
            value={title}
            onChange={(event) => setTitle(event.target.value)}
            errors={errors.title}
            maxLength={150}
            disabled={pending}
            required
          />

          <Button
            type="submit"
            disabled={pending || !title.trim() || !current?.data}
          >
            {pending ? 'Guardando…' : topic ? 'Crear apartado' : 'Crear unidad'}
          </Button>
        </form>
      )}
    </section>
  )
}
