package app.packo.calls

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class NumbersTest {
    @Test
    fun comparesTheLastTenDigits() {
        listOf("9000000001", "+91 90000 00001", "09000000001", "0091-9000000001").forEach { assertEquals("9000000001", phoneKey(it)) }
        listOf(null, "", "121", "+91 12345", "unknown").forEach { assertNull(phoneKey(it)) }
    }

    @Test
    fun acceptsOnlySafeAddresses() {
        assertEquals("https://crm.example.com", serverAddress(" CRM.example.com/ "))
        assertEquals("https://crm.example.com:8443", serverAddress("https://crm.example.com:8443"))
        listOf("", "http://crm.example.com", "https://crm.example.com/login", "https://a@crm.example.com", "crm example", "https://crm.example.com?x=1", "ftp://x.com").forEach { assertNull(it, serverAddress(it)) }
    }
}
