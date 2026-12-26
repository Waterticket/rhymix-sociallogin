/* SNS 해제 */
function clearSns(service)
{
	get_by_id('service1').value = service;
    var dF = get_by_id('clearForm');
	dF.submit();
}
