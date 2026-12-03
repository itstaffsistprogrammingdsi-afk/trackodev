export type RoleType =
  | 'super_admin'
  | 'manager'
  | 'spv'
  | 'admin'
  | 'koordinator'
  | 'hrd'
  | 'user'

type UserLike = {
  role?: string
  roles?: string[]
  division_role?: 'admin' | 'member'
}

export const getUserRole = (
  user?: UserLike | null
): RoleType => {

  if (!user)
    return 'user'

  if (user.division_role) {
    return user.division_role === 'admin' ? 'admin' : 'user'
  }

  if (
    user.role &&
    [
      'super_admin',
      'manager',
      'spv',
      'admin',
      'koordinator',
      'hrd',
      'user'
    ].includes(user.role)
  ) {

    return user.role as RoleType
  }

  if (
    user.roles &&
    user.roles.length > 0
  ) {

    const role = user.roles[0]

    if (
      [
        'super_admin',
        'manager',
        'spv',
        'admin',
        'koordinator',
        'hrd',
        'user'
      ].includes(role)
    ) {

      return role as RoleType
    }
  }

  return 'user'
}
