import { useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { AuthLayout } from '../pages/Login'
import { Button } from './ui'
import { SUPPORT_EMAIL } from '../lib/snippets'

// Shown instead of the dashboard while an operator reviews this signup. The
// backend 403s every dashboard route (account_under_review) until approval,
// which is also when the verification code goes out.
export default function UnderReviewGate() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()

  async function signOut() {
    await logout()
    navigate('/login')
  }

  return (
    <AuthLayout
      title="Your account is being reviewed"
      subtitle={
        <>
          We review some new signups before they can use Sendscape. Once yours is approved, we'll send a verification
          code to <span className="font-medium text-text">{user?.email}</span>.
        </>
      }
    >
      <p className="text-[15px] text-muted">
        Need this sooner? Email{' '}
        <a href={`mailto:${SUPPORT_EMAIL}`} className="text-accent hover:underline">
          {`${SUPPORT_EMAIL}`}
        </a>
        .
      </p>
      <Button type="button" variant="secondary" className="mt-6 w-full" onClick={signOut}>
        Sign out
      </Button>
    </AuthLayout>
  )
}
