// Stat tile artwork. Imported (not served from public/) so Vite fingerprints
// the file names: replacing an icon changes its URL, so the CDN and browsers
// can never keep showing the old one.
import sent from '../assets/stat/sent.webp'
import delivered from '../assets/stat/delivered.webp'
import accepted from '../assets/stat/accepted.webp'
import bounced from '../assets/stat/bounced.webp'
import complained from '../assets/stat/complained.webp'
import failed from '../assets/stat/failed.webp'

export const STAT_ICONS = { sent, delivered, accepted, bounced, complained, failed }
