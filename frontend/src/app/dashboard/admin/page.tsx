"use client";

import AuthGate from "../AuthGate";
import AdminScreen from "./AdminScreen";

export default function AdminPage() {
  return <AuthGate>{({ token, logout }) => <AdminScreen token={token} onLoggedOut={logout} />}</AuthGate>;
}
