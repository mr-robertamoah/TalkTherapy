import { ref } from "vue";

export default function useAlert() {
    
    const DEFAULT_TIME = 50000

    const AlertType = {
        failed: 'failed',
        success: 'success',
        info: 'info',
    }

    const alertData = ref({
        show: false,
        type: '',
        message: '',
        time: 2000,
        data: {},
        // SCRUM-583: a refusal's code, when it has one (Alert.vue shows "Contact support" for `contact_support`).
        code: null,
    })

    const clearAlertData = () => {
        alertData.value.show = false
        alertData.value.type = ''
        alertData.value.message = ''
        alertData.value.time = 2000
        alertData.value.code = null
    }

    const setAlertData = ({ show = true, type = 'success', message = '', time = DEFAULT_TIME, code = null }) => {
        alertData.value.code = code
        alertData.value.type = type
        alertData.value.message = message
        alertData.value.time = time
        alertData.value.show = show
    }

    const setSuccessAlertData = ({ message = '', time = DEFAULT_TIME, data = {} }) => {
        alertData.value.code = null
        alertData.value.type = 'success'
        alertData.value.message = message
        alertData.value.time = time
        alertData.value.show = true
        alertData.value.data = data
    }

    const setFailedAlertData = ({ message = '', time = DEFAULT_TIME, data = {}, code = null }) => {
        alertData.value.code = code
        alertData.value.type = 'failed'
        alertData.value.message = message
        alertData.value.time = time
        alertData.value.show = true
        alertData.value.data = data
    }

    return { alertData, clearAlertData, setAlertData, setFailedAlertData, setSuccessAlertData, AlertType }
}