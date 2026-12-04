import Markdown from 'react-markdown'
import styles from './LessonContent.module.scss'

const allowedElements = [
  'p',
  'strong',
  'em',
  'h2',
  'h3',
  'ul',
  'ol',
  'li',
  'br',
]

const markdownComponents = {
  h2: ({ children }) => <h4>{children}</h4>,
  h3: ({ children }) => <h5>{children}</h5>,
}

export default function LessonContent({ title, blocks = [] }) {
  return (
    <div className={styles.content}>
      {blocks.map((block, index) => {
        if (block.type === 'text') {
          return (
            <div key={index} className={styles.text}>
              {block.body_format === 'markdown' ? (
                <Markdown
                  skipHtml
                  allowedElements={allowedElements}
                  unwrapDisallowed
                  components={markdownComponents}
                >
                  {block.body}
                </Markdown>
              ) : (
                <p className={styles.plain}>{block.body}</p>
              )}
            </div>
          )
        }

        if (block.type === 'image' && block.image) {
          return (
            <figure key={index} className={styles.media}>
              <img
                src={block.image.url}
                alt={block.image.alt}
                loading="lazy"
                decoding="async"
              />
            </figure>
          )
        }

        if (block.type === 'video' && block.video) {
          return (
            <div key={index} className={styles.media}>
              <iframe
                className={styles.video}
                src={block.video.embed_url}
                title={`Vídeo de ${title} (bloque ${index + 1})`}
                loading="lazy"
                referrerPolicy="strict-origin-when-cross-origin"
                allow="fullscreen; picture-in-picture"
                allowFullScreen
              />

              <a
                href={block.video.url}
                target="_blank"
                rel="noopener noreferrer"
              >
                Abrir vídeo en{' '}
                {block.video.provider === 'youtube' ? 'YouTube' : 'Vimeo'}
              </a>
            </div>
          )
        }

        return null
      })}
    </div>
  )
}
