// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { recommended } from '@nextcloud/eslint-config'

export default [
	...recommended,
	{
		// Plain JavaScript without type checking: JSDoc types would be decoration only
		rules: {
			'jsdoc/require-param-type': 'off',
			'jsdoc/require-param-description': 'off',
			'jsdoc/require-jsdoc': 'off',
		},
	},
]
