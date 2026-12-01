"use client";

import AuthGate from "./AuthGate";
import Agenda from "./Agenda";

export default function DashboardPage() {
  return <AuthGate>{({ token, logout }) => <Agenda token={token} onLoggedOut={logout} />}</AuthGate>;
}
