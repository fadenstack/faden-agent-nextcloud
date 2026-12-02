<script setup lang="ts">
import NcButton from '@nextcloud/vue/components/NcButton'
import { t } from '@nextcloud/l10n'
defineProps<{ state: { open: boolean } }>()
const emit = defineEmits<{ toggle: [] }>()
</script>

<template>
	<NcButton class="fadenstack-header-button"
		variant="tertiary"
		:aria-label="t('fadenstack_agent', 'Fadenstack Agent')"
		:aria-expanded="state.open"
		aria-controls="fadenstack-agent-drawer"
		:title="t('fadenstack_agent', 'Fadenstack Agent')"
		@click="emit('toggle')">
		<template #icon>
			<span class="fadenstack-header-icon" aria-hidden="true" />
		</template>
	</NcButton>
</template>

<style>
/* In Nextcloud's top bar the button draws its icon as Nextcloud's own header menus do (@nextcloud/vue NcHeaderMenu,
   Nextcloud 35): the header's text colour, 85 % until hovered, focused or open, and the theme's fade from top to bottom
   (--header-menu-icon-mask; none where a Nextcloud has no such variable). Before, the colour came from a variable
   Nextcloud does not define, so the icon fell back to the dark text colour on the blue bar. */
#fadenstack-agent-header .fadenstack-header-button { --button-size: var(--header-height) !important; height: var(--header-height); opacity: 0.85; color: var(--color-background-plain-text, var(--color-primary-text)) !important; }

#fadenstack-agent-header .fadenstack-header-button:hover,
#fadenstack-agent-header .fadenstack-header-button:focus,
#fadenstack-agent-header .fadenstack-header-button:active,
#fadenstack-agent-header .fadenstack-header-button[aria-expanded='true'] { opacity: 1; }

#fadenstack-agent-header .fadenstack-header-button .button-vue__icon { mask: var(--header-menu-icon-mask, none); }

@media only screen and (max-width: 512px) {
	#fadenstack-agent-header .fadenstack-header-button { --button-size: var(--default-clickable-area) !important; }
}

/* The stack's silhouette (img/app.svg) at 20 px, the size of Nextcloud's header icons. */
.fadenstack-header-icon { display: inline-block; width: 20px; height: 20px; background: currentcolor; mask-image: url('../../img/app.svg'); mask-size: contain; mask-position: center; mask-repeat: no-repeat; }

.fadenstack-viewer-button { display: flex; align-items: center; }

.fadenstack-viewer-button .fadenstack-header-button { color: inherit !important; }
</style>
