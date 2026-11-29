import { Link } from 'react-router'
import styles from './CoachCard.module.scss'

export default function CoachCard({
  coach,
  className = '',
  variant = 'default',
}) {
  const medals = coach.medals ?? []
  const maxVisible = variant === 'course' ? 5 : 6
  const visibleMedals = Math.max(1, Math.min(medals.length, maxVisible))
  const canScroll = medals.length > maxVisible

  if (variant === 'course') {
    const medals = coach.medals ?? []

    return (
      <article
        className={`${styles.card} ${styles.courseCard} ${className}`}
        aria-label={`Coach ${coach.name}`}
      >
        <Link
          to={`/profiles/${coach.id}`}
          className={`${styles.courseProfile} ${
            !coach.avatar_url ? styles.withoutAvatar : ''
          }`}
        >
          <div className={styles.identity}>
            <span className={styles.role}>Coach</span>
            <strong className={styles.name} title={coach.name}>
              {coach.name}
            </strong>
          </div>

          {coach.avatar_url && (
            <img
              className={styles.courseAvatar}
              src={coach.avatar_url}
              alt=""
              width={112}
              height={112}
              loading="lazy"
              decoding="async"
            />
          )}
        </Link>

        <div className={styles.courseMedalsSlot}>
          {medals.length > 0 && (
            <ul
              className={styles.courseMedals}
              style={{ '--visible-medals': visibleMedals }}
              aria-label={`Medallas de ${coach.name}`}
              tabIndex={canScroll ? 0 : undefined}
            >
              {medals.map((medal) => (
                <li
                  key={medal.id}
                  className={styles.courseMedal}
                  title={medal.name}
                >
                  {medal.image_url ? (
                    <img
                      src={medal.image_url}
                      alt={medal.name}
                      width={48}
                      height={48}
                      loading="lazy"
                      decoding="async"
                    />
                  ) : (
                    <span>{medal.name}</span>
                  )}
                </li>
              ))}
            </ul>
          )}
        </div>
      </article>
    )
  }

  return (
    <article
      className={`${styles.card} ${
        !coach.avatar_url ? styles.withoutAvatar : ''
      } ${className}`}
      aria-label={`Coach ${coach.name}`}
    >
      <Link to={`/profiles/${coach.id}`} className={styles.catalogProfile}>
        <div className={styles.identity}>
          <span className={styles.role}>Coach</span>
          <strong className={styles.name}>{coach.name}</strong>
        </div>

        {coach.avatar_url && (
          <img
            className={styles.avatar}
            src={coach.avatar_url}
            alt=""
            width={112}
            height={112}
            loading="lazy"
            decoding="async"
          />
        )}
      </Link>

      {medals.length > 0 && (
        <ul
          className={styles.medals}
          style={{ '--visible-medals': visibleMedals }}
          aria-label={`Medallas de ${coach.name}`}
          tabIndex={canScroll ? 0 : undefined}
        >
          {medals.map((medal) => (
            <li key={medal.id} className={styles.medal} title={medal.name}>
              {medal.image_url ? (
                <img
                  src={medal.image_url}
                  alt={medal.name}
                  width={48}
                  height={48}
                  loading="lazy"
                  decoding="async"
                />
              ) : (
                <span>{medal.name}</span>
              )}
            </li>
          ))}
        </ul>
      )}
    </article>
  )
}
